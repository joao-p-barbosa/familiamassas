<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Integrations\WhatsApp\Bot;
use App\Integrations\WhatsApp\Conector;
use App\Integrations\WhatsApp\ContasDaEquipe;
use App\Integrations\WhatsApp\Conversas;
use App\Integrations\WhatsApp\WhatsApp;

/**
 * CRM (D181): a caixa de conversas do WhatsApp da loja (a "conta 0", a do robô) e do WhatsApp de cada pessoa da equipe.
 *
 * Quem vê o quê: o nível Proprietário vê todas as contas; as outras pessoas veem o número da loja e o próprio WhatsApp.
 * Uma conversa é a dupla (conta, telefone do cliente): o mesmo cliente pode falar com a loja e com uma atendente.
 * "Não lidas" conta as mensagens do cliente depois da última vez que alguém abriu a conversa no CRM (crm_lidas).
 */
final class CrmService
{
    private const LIMITE_DE_CONVERSAS = 300;
    public const FILTROS = ['tudo', 'nao_lidas', 'minhas'];

    public function __construct(private readonly ContasDaEquipe $contas = new ContasDaEquipe()) {}

    /**
     * As contas que esta pessoa vê, com a situação de cada uma (a da loja primeiro).
     * @return list<array{id:int, nome:string, dono:string, estado:string, desde:?string, qr:?string, numero:?string, minha:bool, usuario_id:?int}>
     */
    public function contasVisiveis(array $usuario): array
    {
        $loja = Conector::ativo() ? (new Conector())->situacao() : ['estado' => 'sem_conector', 'desde' => null, 'qr' => null];
        $lista = [[
            'id' => 0, 'nome' => 'WhatsApp da loja', 'dono' => 'Loja', 'estado' => $loja['estado'], 'desde' => $loja['desde'],
            'qr' => self::ehProprietario($usuario) ? $loja['qr'] : null, 'numero' => null, 'minha' => false, 'usuario_id' => null,
        ]];
        foreach ($this->contas->listar() as $c) {
            $minha = $c['usuario_id'] === (int) $usuario['id'];
            if ($minha || self::ehProprietario($usuario)) {
                $lista[] = ['id' => $c['id'], 'nome' => $c['nome'], 'dono' => $minha ? 'Você' : 'Equipe', 'estado' => $c['estado'], 'desde' => $c['desde'],
                            'qr' => $c['qr'], 'numero' => $c['numero'], 'minha' => $minha, 'usuario_id' => $c['usuario_id']];
            }
        }
        return $lista;
    }

    /**
     * A equipe que pode ter WhatsApp no CRM (quem abre o módulo CRM), com a conta de cada um. Só o Proprietário vê.
     * @return list<array{usuario_id:int, nome:string, telefone:string, nivel:string, conta:?array}>
     */
    public function equipe(array $usuario): array
    {
        $this->exigirProprietario($usuario);
        $contas = [];
        foreach ($this->contas->listar() as $c) {
            $contas[$c['usuario_id']] = $c;
        }
        $lista = [];
        foreach ((new \App\Repositories\UsuarioRepository())->listar() as $u) {
            if (!$u['ativo'] || !isset(\App\Controllers\PainelController::telasDe($u)['crm'])) {
                continue;
            }
            $lista[] = ['usuario_id' => $u['id'], 'nome' => $u['nome'], 'telefone' => (string) ($u['telefone'] ?? ''), 'nivel' => $u['perfil'], 'conta' => $contas[$u['id']] ?? null];
        }
        return $lista;
    }

    /** "QR" na linha de uma pessoa: cria a conta dela (se não tem) para o conector abrir a sessão. Cada um pode criar a própria. */
    public function conectar(array $usuario, int $usuarioId): array
    {
        if ($usuarioId !== (int) $usuario['id']) {
            $this->exigirProprietario($usuario);
        }
        $alvo = (new \App\Repositories\UsuarioRepository())->porId($usuarioId);
        if ($alvo === null || !$alvo['ativo'] || !isset(\App\Controllers\PainelController::telasDe($alvo)['crm'])) {
            throw new ErroHttp(422, 'sem_crm', 'Esta pessoa não abre o módulo CRM: marque o módulo na tela Usuários antes.');
        }
        return $this->contas->garantirPara($usuarioId);
    }

    /** "Remover": desconecta o WhatsApp da pessoa do CRM. O dono da conta ou o Proprietário. */
    public function remover(array $usuario, int $contaId): void
    {
        $conta = $this->contas->porId($contaId) ?? throw ErroHttp::naoEncontrado('Esta conta não existe mais.');
        if ($conta['usuario_id'] !== (int) $usuario['id']) {
            $this->exigirProprietario($usuario);
        }
        $this->contas->remover($contaId);
    }

    /**
     * A lista de conversas, da mais recente para a mais antiga.
     * @return list<array{conta:int, telefone:string, nome:?string, ultima:string, ultima_em:?string, de_mim:bool, nao_lidas:int}>
     */
    public function conversas(array $usuario, string $filtro = 'tudo', string $busca = ''): array
    {
        $contas = $this->contasVisiveis($usuario);
        $ids = array_column($contas, 'id');
        if ($filtro === 'minhas') {
            $minha = array_values(array_filter($contas, static fn (array $c): bool => $c['minha']));
            $ids = $minha !== [] ? [$minha[0]['id']] : [0];
        }
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $sql = Banco::conexao()->prepare(
            "SELECT e.conta_id, e.telefone, MAX(e.id) AS ultimo,
                    SUM(CASE WHEN e.direcao = 'in' AND e.id > COALESCE(l.lido_ate, 0) THEN 1 ELSE 0 END) AS nao_lidas
               FROM whatsapp_eventos e
               LEFT JOIN crm_lidas l ON l.conta_id = e.conta_id AND l.telefone = e.telefone
              WHERE e.conta_id IN ({$marcas}) AND e.tipo NOT IN ('falha', 'falha_entrega')
              GROUP BY e.conta_id, e.telefone
              ORDER BY ultimo DESC
              LIMIT " . self::LIMITE_DE_CONVERSAS,
        );
        $sql->execute($ids);
        $linhas = $sql->fetchAll();
        if ($linhas === []) {
            return [];
        }
        $ultimas = $this->eventos(array_map(static fn (array $l): int => (int) $l['ultimo'], $linhas));
        $nomes = $this->nomes(array_values(array_unique(array_column($linhas, 'telefone'))));
        $busca = mb_strtolower(trim($busca));
        $digitos = preg_replace('/\D/', '', $busca) ?? '';
        $lista = [];
        foreach ($linhas as $l) {
            $ultima = $ultimas[(int) $l['ultimo']] ?? null;
            $item = [
                'conta' => (int) $l['conta_id'],
                'telefone' => (string) $l['telefone'],
                'nome' => $nomes[$l['telefone']] ?? null,
                'ultima' => $ultima === null ? '' : self::previa($ultima),
                'ultima_em' => $ultima === null ? null : Relogio::iso($ultima['criado_em']),
                'de_mim' => $ultima !== null && $ultima['direcao'] === 'out',
                'nao_lidas' => (int) $l['nao_lidas'],
            ];
            if ($filtro === 'nao_lidas' && $item['nao_lidas'] === 0) {
                continue;
            }
            if ($busca !== '' && !str_contains(mb_strtolower((string) $item['nome']), $busca) && (strlen($digitos) < 3 || !str_contains($item['telefone'], $digitos))) {
                continue;
            }
            $lista[] = $item;
        }
        return $lista;
    }

    /**
     * Uma conversa, com as mensagens. Abrir marca como lida. Sem mensagens (um cliente do quadro de pedidos que nunca escreveu),
     * devolve a conversa vazia: a pessoa pode escrever primeiro.
     */
    public function conversa(array $usuario, int $conta, string $telefone): array
    {
        $dados = $this->exigirConta($usuario, $conta);
        $mensagens = (new Conversas())->mensagens($telefone, 150, $conta);
        if ($mensagens !== []) {
            $ultimo = max(array_column($mensagens, 'id'));
            Banco::conexao()->prepare('INSERT INTO crm_lidas (conta_id, telefone, lido_ate) VALUES (?, ?, ?)
                                       ON CONFLICT (conta_id, telefone) DO UPDATE SET lido_ate = EXCLUDED.lido_ate')->execute([$conta, $telefone, $ultimo]);
        }
        $conversas = new Conversas();
        $humano = $conta === 0 && $conversas->emAtendimentoHumano($telefone);
        return [
            'conta' => $conta,
            'conta_nome' => $dados['nome'],
            'telefone' => $telefone,
            'nome' => $this->nomes([$telefone])[$telefone] ?? null,
            // A conta da loja sem o canal QR usa a API oficial da Meta (ou o modo simulado): não há estado de conexão para olhar.
            'pode_enviar' => $conta === 0 ? (!Conector::ativo() || in_array($dados['estado'], Conector::ENVIA, true)) : $dados['estado'] === 'conectado',
            'robo' => $conta === 0 ? ($humano ? 'pausado' : 'ativo') : null,
            'mensagens' => array_map(static fn (array $m): array => [
                'id' => $m['id'], 'direcao' => $m['direcao'], 'tipo' => $m['tipo'], 'em' => $m['em'],
                'texto' => $m['texto'] !== '' ? $m['texto'] : self::semTexto($m['tipo']),
                'erro' => $m['erro'],
            ], $mensagens),
        ];
    }

    /**
     * Para o botão de WhatsApp do quadro de pedidos: a conversa mais recente com este telefone entre as contas que a pessoa vê;
     * sem nenhuma, a conta da própria pessoa (se tem) ou a da loja.
     * @return array{conta:int, telefone:string}
     */
    public function abrirPorTelefone(array $usuario, string $telefone): array
    {
        $contas = $this->contasVisiveis($usuario);
        $ids = array_column($contas, 'id');
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $sql = Banco::conexao()->prepare("SELECT conta_id FROM whatsapp_eventos WHERE telefone = ? AND conta_id IN ({$marcas}) ORDER BY id DESC LIMIT 1");
        $sql->execute([$telefone, ...$ids]);
        $conta = $sql->fetchColumn();
        if ($conta === false) {
            $minha = array_values(array_filter($contas, static fn (array $c): bool => $c['minha'] && $c['estado'] === 'conectado'));
            $conta = $minha !== [] ? $minha[0]['id'] : 0;
        }
        return ['conta' => (int) $conta, 'telefone' => $telefone];
    }

    /** Responde (ou escreve primeiro) pelo número da conta. Na conta da loja, a resposta pausa o robô como no celular (D106). */
    public function responder(array $usuario, int $conta, string $telefone, string $texto): array
    {
        $this->exigirConta($usuario, $conta);
        $texto = mb_substr(trim($texto), 0, 4096);
        if ($texto === '') {
            throw ErroHttp::validacao(['texto' => 'Escreva a mensagem.']);
        }
        if ($conta === 0) {
            if (!Conector::ativo() && !WhatsApp::simulado() && !(new Conversas())->janelaAberta($telefone)) {
                throw new ErroHttp(409, 'janela_fechada', 'Já passaram 24 horas da última mensagem do cliente: o WhatsApp só deixa responder quando ele escrever de novo.');
            }
            $r = WhatsApp::enviar($telefone, WhatsApp::texto($texto), 'equipe');
            if (!$r['ok']) {
                throw new ErroHttp(502, 'whatsapp_falhou', 'A mensagem não foi enviada: ' . $r['erro']);
            }
            (new Bot())->equipeRespondeu($telefone);
        } else {
            $r = $this->contas->enviar($conta, $telefone, $texto);
            if (!$r['ok']) {
                throw new ErroHttp(502, 'whatsapp_falhou', 'A mensagem não foi enviada: ' . $r['erro']);
            }
            (new Conversas())->registrarEvento('crm.' . bin2hex(random_bytes(10)), $telefone, 'out', 'text', ['texto' => $texto, 'por' => (string) $usuario['nome']], $conta);
        }
        return $this->conversa($usuario, $conta, $telefone);
    }

    /** Na conta da loja: devolve a conversa ao robô (a mesma ação da tela WhatsApp). */
    public function devolverAoRobo(array $usuario, string $telefone): array
    {
        $this->exigirConta($usuario, 0);
        (new Conversas())->voltarAoBot($telefone);
        return $this->conversa($usuario, 0, $telefone);
    }

    /**
     * O que o conector entregou de uma conta da equipe: mensagens do cliente ("in") e as que a pessoa escreveu no próprio
     * celular ("out"). Só registra: nada de robô nesta conta.
     * @param list<array<string,mixed>> $mensagens
     * @return array{registradas:int, ignoradas:int}
     */
    public function receberDaEquipe(int $conta, array $mensagens): array
    {
        $r = ['registradas' => 0, 'ignoradas' => 0];
        if ($this->contas->porId($conta) === null) {
            return ['registradas' => 0, 'ignoradas' => count($mensagens)];
        }
        $conversas = new Conversas();
        foreach (array_slice($mensagens, 0, 50) as $m) {
            $telefone = is_array($m) ? preg_replace('/\D/', '', (string) ($m['telefone'] ?? '')) : '';
            $id = is_array($m) ? trim((string) ($m['id'] ?? '')) : '';
            if ($telefone === null || strlen($telefone) < 10 || strlen($telefone) > 15 || $id === '') {
                $r['ignoradas']++;
                continue;
            }
            $texto = mb_substr(trim((string) ($m['texto'] ?? '')), 0, 4096);
            $tipo = in_array($m['tipo'] ?? 'text', ['text', 'audio', 'imagem', 'local', 'outro'], true) ? (string) ($m['tipo'] ?? 'text') : 'outro';
            $direcao = ($m['direcao'] ?? 'in') === 'out' ? 'out' : 'in';
            $resumo = ['texto' => $texto] + (isset($m['nome']) && $direcao === 'in' ? ['nome' => mb_substr((string) $m['nome'], 0, 80)] : []);
            $conversas->registrarEvento('c' . $conta . ':' . mb_substr($id, 0, 150), $telefone, $direcao, $tipo, $resumo, $conta)
                ? $r['registradas']++ : $r['ignoradas']++;
        }
        return $r;
    }

    private function exigirConta(array $usuario, int $conta): array
    {
        foreach ($this->contasVisiveis($usuario) as $c) {
            if ($c['id'] === $conta) {
                return $c;
            }
        }
        throw ErroHttp::naoEncontrado('Esta conversa não existe ou não é sua.');
    }

    private function exigirProprietario(array $usuario): void
    {
        if (!self::ehProprietario($usuario)) {
            throw new ErroHttp(403, 'sem_permissao', 'Só o proprietário gerencia o WhatsApp da equipe.');
        }
    }

    private static function ehProprietario(array $usuario): bool
    {
        return ($usuario['perfil'] ?? '') === 'admin';
    }

    /** @param list<int> $ids @return array<int, array> */
    private function eventos(array $ids): array
    {
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $sql = Banco::conexao()->prepare("SELECT id, direcao, tipo, payload_resumido, criado_em FROM whatsapp_eventos WHERE id IN ({$marcas})");
        $sql->execute($ids);
        $lista = [];
        foreach ($sql->fetchAll() as $e) {
            $lista[(int) $e['id']] = $e;
        }
        return $lista;
    }

    /**
     * O nome de cada telefone: o do cadastro de clientes (o que ele deu num pedido); sem cadastro, o nome do perfil dele no
     * WhatsApp (a última mensagem que trouxe o nome).
     * @param list<string> $telefones @return array<string,string>
     */
    private function nomes(array $telefones): array
    {
        if ($telefones === []) {
            return [];
        }
        $nomes = [];
        foreach (array_chunk($telefones, 200) as $parte) {
            $marcas = implode(',', array_fill(0, count($parte), '?'));
            $sql = Banco::conexao()->prepare("SELECT telefone, payload_resumido FROM whatsapp_eventos WHERE direcao = 'in' AND telefone IN ({$marcas}) AND payload_resumido LIKE '%\"nome\"%' ORDER BY id");
            $sql->execute($parte);
            foreach ($sql->fetchAll() as $e) {
                $nome = json_decode((string) $e['payload_resumido'], true)['nome'] ?? null;
                if (is_string($nome) && trim($nome) !== '') {
                    $nomes[$e['telefone']] = trim($nome);
                }
            }
            $sql = Banco::conexao()->prepare("SELECT telefone, nome FROM clientes WHERE telefone IN ({$marcas})");
            $sql->execute($parte);
            foreach ($sql->fetchAll() as $c) {
                if (trim((string) $c['nome']) !== '') {
                    $nomes[$c['telefone']] = trim((string) $c['nome']);
                }
            }
        }
        return $nomes;
    }

    private static function previa(array $evento): string
    {
        $resumo = json_decode((string) $evento['payload_resumido'], true);
        $texto = is_array($resumo) ? trim((string) ($resumo['texto'] ?? '')) : '';
        $texto = $texto !== '' ? $texto : self::semTexto((string) $evento['tipo']);
        return mb_substr(preg_replace('/\s+/', ' ', $texto) ?? '', 0, 120);
    }

    private static function semTexto(string $tipo): string
    {
        return match ($tipo) {
            'audio' => 'Mensagem de voz',
            'imagem' => 'Foto',
            'local' => 'Localização',
            default => 'Mensagem sem texto',
        };
    }
}
