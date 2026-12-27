<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Banco;
use App\Core\ErroHttp;
use App\Core\Relogio;
use App\Integrations\Impressao\Comanda;
use App\Integrations\WhatsApp\Avisos;
use App\Repositories\PedidoRepository;
use App\Repositories\RotaRepository;

/**
 * O app do entregador (D146), etapa 2: a tela inicial, o estado (disponível ou não) e a inclusão de pedidos na rota pelo QR
 * da comanda (ou pelo número do dia, quando o papel não lê). Quem decide se um pedido pode ir para a rota é o servidor.
 * D147: o mapa da rota (a loja e a linha pelas ruas, loja → clientes → loja) e a troca da sequência dos clientes.
 * D148: sair para entrega e concluir cada entrega (os pedidos andam no quadro e o cliente é avisado).
 * D151: a rota na rua: ocorrência (não deu para entregar), voltar para a loja, encerrar e o GPS do celular durante a rota.
 *
 * Toda operação é da pessoa logada: a rota é sempre a dela (nunca vem um id de rota do navegador).
 */
final class EntregaService
{
    /** Pedido nessas etapas pode entrar numa rota (o motoboy pode pegar o saco antes de a cozinha marcar "Pronto" no quadro). */
    private const PODE_ENTRAR = ['novo', 'em_preparo', 'pronto', 'saiu_entrega'];

    /** Os tipos de ocorrência (D151): o que o entregador escolhe quando não deu para entregar. */
    public const OCORRENCIAS = [
        'cliente_ausente' => 'Cliente ausente',
        'endereco_incorreto' => 'Endereço incorreto',
        'recusou' => 'Cliente recusou o pedido',
        'sem_acesso' => 'Problema de acesso ao endereço',
        'outro' => 'Outro',
    ];

    /** De quanto em quanto tempo o celular manda a posição (D151): ajustável nas Configurações, de 10 a 60 s. */
    public const GPS_PADRAO_SEGUNDOS = 15;

    /** O QR da comanda leva "<site>/e/<codigo>"; o código do pedido tem 16 letras de 0 a f. */
    private const CODIGO = '/(?:^|\/e\/)([0-9a-f]{16})(?:[\/?#]|$)/';

    public function __construct(
        private readonly RotaRepository $rotas = new RotaRepository(),
        private readonly PedidoRepository $pedidos = new PedidoRepository(),
    ) {}

    /**
     * Tela inicial: quem é, o estado, os números do dia, o ponto da loja (de onde a rota sai e para onde volta, no mapa) e a
     * rota aberta com as paradas e a linha.
     */
    public function inicio(array $usuario): array
    {
        $id = (int) $usuario['id'];
        $rota = $this->rotas->abertaDe($id);
        return [
            'entregador' => ['id' => $id, 'nome' => (string) $usuario['nome']],
            'estado' => $rota !== null && $rota['status'] !== 'montando' ? 'em_rota' : ($this->rotas->disponivel($id) ? 'disponivel' : 'indisponivel'),
            'numeros' => $this->rotas->numerosDoDia($id),
            'loja' => $this->pontoDaLoja(),
            'rota' => $rota === null ? null : $this->rotaCompleta($rota),
            'gps' => ['intervalo_segundos' => self::intervaloDoGps()],
            'ocorrencias' => self::OCORRENCIAS,
        ];
    }

    public static function intervaloDoGps(): int
    {
        return max(10, min(60, (new \App\Repositories\ConfigRepository())->inteiro('gps_intervalo_segundos', self::GPS_PADRAO_SEGUNDOS)));
    }

    public function definirDisponivel(array $usuario, mixed $disponivel): array
    {
        if (!is_bool($disponivel)) {
            throw ErroHttp::validacao(['disponivel' => 'Diga se está disponível (sim ou não).']);
        }
        $this->rotas->definirDisponivel((int) $usuario['id'], $disponivel);
        return $this->inicio($usuario);
    }

    /** Lê o QR (ou o número) e diz se o pedido pode entrar na rota, com o que o entregador precisa conferir. Não grava nada. */
    public function consultar(array $usuario, array $dados): array
    {
        $pedido = $this->localizar($dados);
        $this->conferirSePodeEntrar($pedido, (int) $usuario['id']);
        return ['pedido' => self::resumo($pedido)];
    }

    /**
     * Inclui o pedido na rota da pessoa (cria a rota "montando" se não houver). A chave vem do celular: o mesmo toque
     * reenviado (sem sinal, toque duplo) não inclui de novo e devolve a tela como está.
     */
    public function incluir(array $usuario, array $dados): array
    {
        $chave = self::chave($dados['chave'] ?? null);
        if ($this->rotas->eventoExiste($chave)) {
            return $this->inicio($usuario);
        }
        $entregadorId = (int) $usuario['id'];
        $pedido = $this->localizar($dados);
        $this->conferirSePodeEntrar($pedido, $entregadorId);
        try {
            Banco::transacao(function (\PDO $pdo) use ($entregadorId, $pedido, $chave): void {
                $rotaId = $this->rotas->abrir($pdo, $entregadorId);
                $status = $pdo->prepare('SELECT status FROM rotas WHERE id = ?');
                $status->execute([$rotaId]);
                if ($status->fetchColumn() !== 'montando') {
                    throw self::rotaComecou();
                }
                $this->rotas->incluir($pdo, $rotaId, (int) $pedido['id'], $entregadorId);
                $this->rotas->registrarEvento($pdo, $chave, 'incluiu', $entregadorId, $rotaId, (int) $pedido['id']);
            });
        } catch (\PDOException $e) {
            // Duas leituras ao mesmo tempo: o índice único não deixou o pedido entrar em duas rotas abertas.
            $this->conferirSePodeEntrar($this->pedidos->porId((int) $pedido['id']) ?? $pedido, $entregadorId);
            throw new ErroHttp(409, 'em_outra_rota', 'Outra pessoa acabou de incluir este pedido.');
        }
        $this->darPontoPeloEndereco($pedido);
        $this->organizar($entregadorId);
        return $this->inicio($usuario);
    }

    /**
     * Volta para a ordem sugerida pelo sistema (D150): o entregador mexeu na sequência e quer a do sistema de novo. Só antes de
     * sair; a mesma conta da inclusão (menor tempo total, da loja e de volta).
     */
    public function sugerir(array $usuario): array
    {
        $entregadorId = (int) $usuario['id'];
        $rota = $this->rotas->abertaDe($entregadorId);
        if ($rota === null) {
            throw ErroHttp::naoEncontrado('Você não tem rota aberta.');
        }
        if ($rota['status'] !== 'montando') {
            throw self::rotaComecou('Sua rota já começou: a ordem fica como está.');
        }
        $this->organizar($entregadorId, true);
        Banco::transacao(fn (\PDO $pdo): bool => $this->rotas->registrarEvento($pdo, 'sugeriu-' . $rota['id'] . '-' . bin2hex(random_bytes(6)), 'sugeriu', $entregadorId, (int) $rota['id'], null));
        return $this->inicio($usuario);
    }

    /**
     * O entregador muda a sequência dos clientes antes de sair (D147). Vem a lista inteira das paradas, na ordem nova: se a
     * rota mudou enquanto ele mexia (incluiu ou tirou em outro aparelho), a lista não bate e nada é gravado.
     */
    public function reordenar(array $usuario, array $dados): array
    {
        $ids = $dados['paradas'] ?? null;
        if (!is_array($ids) || $ids === [] || !array_is_list($ids) || array_filter($ids, static fn (mixed $id): bool => !is_int($id)) !== []) {
            throw ErroHttp::validacao(['paradas' => 'Mande a nova ordem das paradas.']);
        }
        $entregadorId = (int) $usuario['id'];
        $rota = $this->rotas->abertaDe($entregadorId);
        if ($rota === null) {
            throw ErroHttp::naoEncontrado('Você não tem rota aberta.');
        }
        if ($rota['status'] !== 'montando') {
            throw self::rotaComecou('Sua rota já começou: a ordem fica como está.');
        }
        $atuais = array_map(static fn (array $p): int => $p['id'], $this->rotas->paradas((int) $rota['id']));
        $novos = $ids;
        sort($atuais);
        sort($novos);
        if ($novos !== $atuais) {
            throw new ErroHttp(409, 'ordem_desatualizada', 'A rota mudou enquanto você mexia. Confira os pedidos e tente de novo.');
        }
        Banco::transacao(function (\PDO $pdo) use ($rota, $ids, $entregadorId): void {
            $this->rotas->reordenar($pdo, (int) $rota['id'], $ids);
            $this->rotas->registrarEvento($pdo, 'ordem-' . $rota['id'] . '-' . bin2hex(random_bytes(6)), 'reordenou', $entregadorId, (int) $rota['id'], null, ['paradas' => $ids]);
        });
        $this->refazerLinha((int) $rota['id'], $this->paradasComPonto((int) $rota['id']));
        return $this->inicio($usuario);
    }

    /** Tira um pedido da rota que ainda não começou (ele volta a ficar sem entregador no quadro). */
    public function remover(array $usuario, int $paradaId): array
    {
        $entregadorId = (int) $usuario['id'];
        $rota = $this->rotas->abertaDe($entregadorId);
        if ($rota === null) {
            throw ErroHttp::naoEncontrado('Você não tem rota aberta.');
        }
        if ($rota['status'] !== 'montando') {
            throw self::rotaComecou('Sua rota já começou: não dá para tirar pedidos dela.');
        }
        $removido = Banco::transacao(fn (\PDO $pdo): ?int => $this->rotas->remover($pdo, $paradaId, (int) $rota['id']));
        if ($removido === null) {
            throw ErroHttp::naoEncontrado('Este pedido não está na sua rota.');
        }
        Banco::transacao(fn (\PDO $pdo): bool => $this->rotas->registrarEvento($pdo, 'tirou-' . $paradaId . '-' . bin2hex(random_bytes(4)), 'tirou', $entregadorId, (int) $rota['id'], $removido));
        $this->organizar($entregadorId);
        return $this->inicio($usuario);
    }

    /**
     * Sair para entrega (D148): a rota vira "em rota" e cada pedido vai para "Saiu para entrega" no quadro (o cliente é avisado,
     * como quando a loja move o cartão). Pedido cancelado dentro da rota segura a saída: a sacola tem de voltar ao balcão antes.
     * O mesmo toque repetido (sem sinal, toque duplo) não sai duas vezes.
     */
    public function sair(array $usuario): array
    {
        $entregadorId = (int) $usuario['id'];
        $rota = $this->rotas->abertaDe($entregadorId);
        if ($rota === null) {
            throw ErroHttp::naoEncontrado('Você não tem rota aberta.');
        }
        if ($rota['status'] !== 'montando') {
            return $this->inicio($usuario);
        }
        $pedidos = [];
        foreach ($this->rotas->paradas((int) $rota['id']) as $p) {
            $pedidos[] = $this->pedidos->porId($p['pedido_id']);
        }
        $pedidos = array_values(array_filter($pedidos));
        if ($pedidos === []) {
            throw new ErroHttp(409, 'rota_vazia', 'Inclua pelo menos um pedido antes de sair.');
        }
        foreach ($pedidos as $pedido) {
            if ($pedido['status'] === 'cancelado') {
                throw new ErroHttp(409, 'pedido_cancelado', 'O pedido #' . Comanda::numero($pedido) . ' foi cancelado: tire da rota e devolva a sacola no balcão.');
            }
        }
        $saiu = Banco::transacao(function (\PDO $pdo) use ($rota, $entregadorId): bool {
            if (!$this->rotas->iniciar($pdo, (int) $rota['id'])) {
                return false;
            }
            $this->rotas->registrarEvento($pdo, 'saiu-' . $rota['id'], 'saiu', $entregadorId, (int) $rota['id'], null);
            return true;
        });
        if ($saiu) {
            foreach ($pedidos as $pedido) {
                $this->moverPedido($pedido, 'saiu_entrega', $usuario);
            }
        }
        return $this->inicio($usuario);
    }

    /**
     * Concluir a entrega (D148): a parada fica "entregue" e o pedido "Concluído" no quadro (o cliente é avisado). A parada que
     * teve ocorrência também pode ser entregue depois (o cliente apareceu). D151: observação opcional e a hora do toque ($dados
     * ['em'], quando chega depois, sem sinal). D167: a última resolvida fecha a rota sozinha (ver terminarSeResolvida).
     * O mesmo toque repetido não conclui duas vezes.
     */
    public function concluir(array $usuario, int $paradaId, array $dados = []): array
    {
        [$rota, $parada] = $this->paradaNaRua($usuario, $paradaId, 'Toque em "Sair para entrega" antes de concluir.');
        if ($parada['status'] === 'entregue') {
            return $this->inicio($usuario);
        }
        $observacao = self::observacao($dados['observacao'] ?? null);
        $pedido = $this->pedidos->porId($parada['pedido_id']);
        if ($pedido !== null && $pedido['status'] === 'cancelado') {
            throw new ErroHttp(409, 'pedido_cancelado', 'O pedido #' . Comanda::numero($pedido) . ' foi cancelado. Fale com a loja antes de entregar.');
        }
        $quando = self::quando($dados['em'] ?? null, $rota);
        $entregadorId = (int) $usuario['id'];
        $feito = Banco::transacao(function (\PDO $pdo) use ($rota, $parada, $entregadorId, $quando, $observacao): bool {
            if (!$this->rotas->concluirParada($pdo, $parada['id'], (int) $rota['id'], $quando, $observacao)) {
                return false;
            }
            $this->rotas->registrarEvento($pdo, 'entregou-' . $parada['id'], 'entregou', $entregadorId, (int) $rota['id'], $parada['pedido_id'],
                $observacao === null ? [] : ['observacao' => $observacao], $quando);
            return true;
        });
        if ($feito && $pedido !== null) {
            $this->moverPedido($pedido, 'concluido', $usuario);
        }
        return $this->terminarSeResolvida($usuario, (int) $rota['id']);
    }

    /**
     * Ocorrência (D151): não deu para entregar. A parada sai das pendentes com o tipo e a observação, o pedido continua "Saiu
     * para entrega" (nunca vira entregue sozinho) e a loja vê na Central. "Outro" pede a observação.
     */
    public function ocorrencia(array $usuario, int $paradaId, array $dados): array
    {
        $tipo = $dados['tipo'] ?? null;
        if (!is_string($tipo) || !isset(self::OCORRENCIAS[$tipo])) {
            throw ErroHttp::validacao(['tipo' => 'Escolha o que aconteceu.']);
        }
        $observacao = self::observacao($dados['observacao'] ?? null);
        if ($tipo === 'outro' && $observacao === null) {
            throw ErroHttp::validacao(['observacao' => 'Conte em poucas palavras o que aconteceu.']);
        }
        [$rota, $parada] = $this->paradaNaRua($usuario, $paradaId, 'Toque em "Sair para entrega" antes de registrar.');
        if ($parada['status'] !== 'pendente') {
            return $this->inicio($usuario);
        }
        $quando = self::quando($dados['em'] ?? null, $rota);
        $entregadorId = (int) $usuario['id'];
        Banco::transacao(function (\PDO $pdo) use ($rota, $parada, $entregadorId, $tipo, $observacao, $quando): void {
            if ($this->rotas->registrarOcorrencia($pdo, $parada['id'], (int) $rota['id'], $tipo, $observacao, $quando)) {
                $this->rotas->registrarEvento($pdo, 'ocorrencia-' . $parada['id'], 'ocorrencia', $entregadorId, (int) $rota['id'], $parada['pedido_id'],
                    ['tipo' => $tipo, 'observacao' => $observacao], $quando);
            }
        });
        return $this->terminarSeResolvida($usuario, (int) $rota['id']);
    }

    /**
     * D182: a loja finalizou pelo quadro um pedido de entrega (o entregador não concluiu no app, ou nem montou a rota). Se o
     * pedido está numa rota aberta, ele não pode ficar preso nela: na rota que ainda não saiu, a parada sai (o entregador
     * marcado no pedido continua, para o faturamento); na que já saiu, a parada fica entregue, com a observação, e a rota fecha
     * sozinha se não sobrar nada (a mesma regra do D167). Chamado depois de o pedido já estar "Concluído".
     */
    public function finalizadoPelaLoja(int $pedidoId, array $usuario): void
    {
        $parada = $this->rotas->paradaAtivaDoPedido($pedidoId);
        if ($parada === null) {
            return;
        }
        $rota = $this->rotas->porId($parada['rota_id']);
        if ($rota === null || !in_array($rota['status'], RotaRepository::ABERTAS, true)) {
            return;
        }
        $rotaId = (int) $rota['id'];
        $entregadorId = (int) $rota['entregador_id'];
        if ($rota['status'] === 'montando') {
            Banco::transacao(function (\PDO $pdo) use ($parada, $rotaId, $entregadorId, $pedidoId): void {
                $this->rotas->remover($pdo, $parada['id'], $rotaId);
                $pdo->prepare('UPDATE pedidos SET entregador_id = ? WHERE id = ?')->execute([$entregadorId, $pedidoId]);
            });
            return;
        }
        $observacao = 'Finalizado pela loja (' . self::primeiroNome($usuario['nome'] ?? null) . ')';
        Banco::transacao(function (\PDO $pdo) use ($parada, $rotaId, $entregadorId, $pedidoId, $observacao): void {
            if ($this->rotas->concluirParada($pdo, $parada['id'], $rotaId, null, $observacao)) {
                $this->rotas->registrarEvento($pdo, 'loja-finalizou-' . $parada['id'], 'entregou', $entregadorId, $rotaId, $pedidoId,
                    ['observacao' => $observacao, 'pela_loja' => true]);
            }
        });
        $this->fecharSeResolvida($rotaId, $entregadorId);
    }

    /**
     * D167 (pedido do dono): sem nada pendente, a rota não espera "Voltar para a loja" e "Cheguei na loja". Tudo entregue: ela
     * encerra na hora (o GPS para e o entregador já pode montar a próxima). Com ocorrência, ela fica "voltando": o pedido volta
     * na sacola, o cliente continua vendo o aviso, o entregador ainda pode concluir se o cliente aparecer, e um toque em
     * "Cheguei na loja" encerra. Uma falha aqui não desfaz a entrega já gravada: o botão de encerrar continua na tela.
     */
    private function terminarSeResolvida(array $usuario, int $rotaId): array
    {
        $encerrou = $this->fecharSeResolvida($rotaId, (int) $usuario['id']);
        return $this->inicio($usuario) + ($encerrou ? ['encerrada' => $this->resumoDaRota($rotaId)] : []);
    }

    /** A regra do D167 sem a tela do entregador: true = a rota encerrou agora. */
    private function fecharSeResolvida(int $rotaId, int $entregadorId): bool
    {
        $encerrou = false;
        try {
            $encerrou = Banco::transacao(function (\PDO $pdo) use ($rotaId, $entregadorId): bool {
                if ($this->rotas->contarPendentes($pdo, $rotaId) > 0) {
                    return false;
                }
                $ocorrencias = $pdo->prepare("SELECT COUNT(*) FROM rota_paradas WHERE rota_id = ? AND status = 'ocorrencia'");
                $ocorrencias->execute([$rotaId]);
                $comOcorrencia = (int) $ocorrencias->fetchColumn() > 0;
                $ocorrencias->closeCursor();
                if ($comOcorrencia) {
                    if ($this->rotas->iniciarRetorno($pdo, $rotaId)) {
                        $this->rotas->registrarEvento($pdo, 'voltou-' . $rotaId, 'voltou', $entregadorId, $rotaId, null);
                    }
                    return false;
                }
                if (!$this->rotas->encerrar($pdo, $rotaId)) {
                    return false;
                }
                $this->rotas->registrarEvento($pdo, 'encerrou-' . $rotaId, 'encerrou', $entregadorId, $rotaId, null);
                return true;
            });
        } catch (\Throwable $e) {
            error_log('[entregas] a rota ' . $rotaId . ' não fechou sozinha: ' . $e->getMessage());
        }
        return $encerrou;
    }

    /** Voltar para a loja (D151): só com todas as entregas resolvidas (entregues ou com ocorrência). O GPS continua. */
    public function voltar(array $usuario): array
    {
        $rota = $this->rotaNaRua($usuario);
        if ($rota['status'] === 'retornando') {
            return $this->inicio($usuario);
        }
        $entregadorId = (int) $usuario['id'];
        Banco::transacao(function (\PDO $pdo) use ($rota, $entregadorId): void {
            $faltam = $this->rotas->contarPendentes($pdo, (int) $rota['id']);
            if ($faltam > 0) {
                throw new ErroHttp(409, 'entregas_pendentes', $faltam === 1 ? 'Ainda falta 1 entrega.' : "Ainda faltam {$faltam} entregas.");
            }
            if ($this->rotas->iniciarRetorno($pdo, (int) $rota['id'])) {
                $this->rotas->registrarEvento($pdo, 'voltou-' . $rota['id'], 'voltou', $entregadorId, (int) $rota['id'], null);
            }
        });
        return $this->inicio($usuario);
    }

    /**
     * Encerrar a rota na loja (D151): guarda a hora e a distância andada, para o GPS e libera o entregador para a próxima. Os
     * pedidos com ocorrência continuam "Saiu para entrega" no quadro, para a loja decidir (cancelar ou mandar de novo).
     */
    public function encerrar(array $usuario): array
    {
        $rota = $this->rotaNaRua($usuario);
        $entregadorId = (int) $usuario['id'];
        Banco::transacao(function (\PDO $pdo) use ($rota, $entregadorId): void {
            $faltam = $this->rotas->contarPendentes($pdo, (int) $rota['id']);
            if ($faltam > 0) {
                throw new ErroHttp(409, 'entregas_pendentes', $faltam === 1 ? 'Ainda falta 1 entrega.' : "Ainda faltam {$faltam} entregas.");
            }
            if ($this->rotas->encerrar($pdo, (int) $rota['id'])) {
                $this->rotas->registrarEvento($pdo, 'encerrou-' . $rota['id'], 'encerrou', $entregadorId, (int) $rota['id'], null);
            }
        });
        return $this->inicio($usuario) + ['encerrada' => $this->resumoDaRota((int) $rota['id'])];
    }

    /** O resumo da rota que acabou de fechar, para a tela do entregador. */
    private function resumoDaRota(int $rotaId): array
    {
        $rota = $this->rotas->porId($rotaId);
        $ps = $this->rotas->paradas($rotaId);
        $inicio = $rota['iniciada_em'] === null ? null : strtotime($rota['iniciada_em']);
        $fim = $rota['encerrada_em'] === null ? null : strtotime($rota['encerrada_em']);
        return [
            'entregues' => count(array_filter($ps, static fn (array $p): bool => $p['status'] === 'entregue')),
            'ocorrencias' => count(array_filter($ps, static fn (array $p): bool => $p['status'] === 'ocorrencia')),
            'minutos' => $inicio !== null && $fim !== null ? (int) round(($fim - $inicio) / 60) : null,
            'km' => $rota['km_percorrido'],
        ];
    }

    /**
     * O GPS do celular durante a rota (D151). Vem uma lista: a posição da vez e as que ficaram guardadas sem sinal. Cada uma vai
     * para a rota em que o entregador estava naquela hora; posição fora de rota (antes de sair, depois de encerrar) é descartada:
     * a loja só acompanha quem está na rua. Posição inválida, do futuro ou de mais de 24 h é ignorada, e duas com menos de
     * 5 s de diferença viram uma (o celular não enche o banco). "ativa": false diz ao celular para desligar o envio.
     */
    public function posicoes(array $usuario, array $dados): array
    {
        $lista = $dados['pontos'] ?? null;
        if (!is_array($lista) || !array_is_list($lista) || $lista === [] || count($lista) > 200) {
            throw ErroHttp::validacao(['pontos' => 'Mande de 1 a 200 posições.']);
        }
        $entregadorId = (int) $usuario['id'];
        $agora = time();
        $validos = [];
        foreach ($lista as $p) {
            $lat = is_array($p) ? ($p['lat'] ?? null) : null;
            $lng = is_array($p) ? ($p['lng'] ?? null) : null;
            $t = is_array($p) && is_string($p['em'] ?? null) ? strtotime($p['em']) : false;
            if (!is_int($lat) && !is_float($lat) || !is_int($lng) && !is_float($lng) || abs($lat) > 90 || abs($lng) > 180
                || ($lat == 0 && $lng == 0) || $t === false || $t > $agora + 120 || $t < $agora - 86400) {
                continue;
            }
            $num = static fn (mixed $v, float $max): ?float => (is_int($v) || is_float($v)) && $v >= 0 && $v <= $max ? round((float) $v, 1) : null;
            $validos[] = ['lat' => (float) $lat, 'lng' => (float) $lng, 'precisao_m' => $num($p['precisao'] ?? null, 100000), 'velocidade' => $num($p['velocidade'] ?? null, 100), 't' => min($t, $agora)];
        }
        usort($validos, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);
        $rotas = $this->rotas->rotasNaRuaDe($entregadorId);
        $ultima = $this->rotas->ultimaPosicaoEm($entregadorId);
        $ultimoT = $ultima === null ? 0 : (int) strtotime($ultima . ' UTC');
        $aceitos = [];
        foreach ($validos as $p) {
            if ($p['t'] - $ultimoT < 5) {
                continue;
            }
            $rotaId = null;
            foreach ($rotas as $r) {
                $fim = $r['fim'] === null ? PHP_INT_MAX : strtotime($r['fim'] . ' UTC') + 60;
                if ($p['t'] >= strtotime($r['inicio'] . ' UTC') - 60 && $p['t'] <= $fim) {
                    $rotaId = $r['id'];
                }
            }
            if ($rotaId === null) {
                continue;
            }
            $aceitos[] = ['rota_id' => $rotaId, 'lat' => $p['lat'], 'lng' => $p['lng'], 'precisao_m' => $p['precisao_m'], 'velocidade' => $p['velocidade'], 'registrada_em' => gmdate('Y-m-d H:i:s', $p['t'])];
            $ultimoT = $p['t'];
        }
        $this->rotas->gravarPosicoes($entregadorId, $aceitos);
        $aberta = $this->rotas->abertaDe($entregadorId);
        return [
            'gravadas' => count($aceitos),
            'ativa' => $aberta !== null && $aberta['status'] !== 'montando',
            'intervalo_segundos' => self::intervaloDoGps(),
        ];
    }

    /** A rota que já saiu (em rota ou voltando) da pessoa logada. */
    private function rotaNaRua(array $usuario): array
    {
        $rota = $this->rotas->abertaDe((int) $usuario['id']);
        if ($rota === null) {
            throw ErroHttp::naoEncontrado('Você não tem rota aberta.');
        }
        if ($rota['status'] === 'montando') {
            throw new ErroHttp(409, 'rota_nao_saiu', 'Toque em "Sair para entrega" primeiro.');
        }
        return $rota;
    }

    /** @return array{0: array, 1: array} a rota que já saiu e a parada dela (nunca de outra pessoa) */
    private function paradaNaRua(array $usuario, int $paradaId, string $antesDeSair): array
    {
        $rota = $this->rotas->abertaDe((int) $usuario['id']);
        if ($rota === null) {
            throw ErroHttp::naoEncontrado('Você não tem rota aberta.');
        }
        $parada = null;
        foreach ($this->rotas->paradas((int) $rota['id']) as $p) {
            if ($p['id'] === $paradaId) {
                $parada = $p;
            }
        }
        if ($parada === null) {
            throw ErroHttp::naoEncontrado('Este pedido não está na sua rota.');
        }
        if ($rota['status'] === 'montando') {
            throw new ErroHttp(409, 'rota_nao_saiu', $antesDeSair);
        }
        return [$rota, $parada];
    }

    /** Observação do entregador: até 300 letras; vazia = null. */
    private static function observacao(mixed $texto): ?string
    {
        if ($texto !== null && !is_string($texto)) {
            throw ErroHttp::validacao(['observacao' => 'A observação tem de ser um texto.']);
        }
        $texto = trim(preg_replace('/\s+/u', ' ', (string) $texto) ?? '');
        return $texto === '' ? null : mb_substr($texto, 0, 300);
    }

    /**
     * A hora em que o entregador tocou (ISO do celular), quando a ação chega depois, sem sinal. Nunca no futuro nem antes de a
     * rota sair; inválida = agora.
     */
    private static function quando(mixed $em, array $rota): string
    {
        $agora = time();
        $t = is_string($em) ? strtotime($em) : false;
        $inicio = $rota['iniciada_em'] === null ? $agora : (int) strtotime($rota['iniciada_em']);
        if ($t === false || $t > $agora) {
            $t = $agora;
        }
        return gmdate('Y-m-d H:i:s', max($t, $inicio));
    }

    /**
     * Move o pedido no quadro pelo mesmo caminho da tela Pedidos (avisa o cliente e o iFood). Se a loja já moveu (ou outra
     * pessoa moveu ao mesmo tempo), a rota segue: a etapa do pedido não segura a do entregador.
     */
    private function moverPedido(array $pedido, string $para, array $usuario): void
    {
        $atual = $this->pedidos->porId((int) $pedido['id']);
        if ($atual === null || $atual['status'] === $para || in_array($atual['status'], PedidoRepository::ENCERRADOS, true)) {
            return;
        }
        try {
            (new PedidoService())->mudarStatus((int) $pedido['id'], $para, null, $usuario);
        } catch (ErroHttp $e) {
            error_log('[entregas] o pedido ' . $pedido['id'] . ' não foi para "' . $para . '": ' . $e->getMessage());
        }
    }

    // ---------- O mapa ----------

    /** O local da loja marcado nas Configurações (D99), ou null quando ainda não foi marcado. */
    private function pontoDaLoja(): ?array
    {
        $r = (new TaxaDeEntrega())->regras();
        return $r['lat'] === null || $r['lng'] === null ? null : ['lat' => $r['lat'], 'lng' => $r['lng']];
    }

    /**
     * Refaz a linha da rota aberta: sai da loja, passa pelos clientes na ordem e volta (D147). Cliente sem ponto no mapa fica
     * de fora da linha. Sem resposta do OSRM, a linha fica vazia e o app liga os pontos em linha reta.
     */
    /**
     * Arruma a rota que está sendo montada depois de incluir ou tirar (D150): enquanto o entregador não mexeu na ordem, ela é a
     * sugerida (SequenciaDaRota); depois que ele mexeu ("manual"), a dele fica e o pedido novo entra no fim. $forcar: o botão
     * "Usar a ordem sugerida". Cliente sem ponto no mapa vai para o fim, na ordem em que estava. Por último, a linha pelas ruas.
     */
    private function organizar(int $entregadorId, bool $forcar = false): void
    {
        $rota = $this->rotas->abertaDe($entregadorId);
        if ($rota === null) {
            return;
        }
        $paradas = $this->paradasComPonto((int) $rota['id']);
        if ($rota['status'] === 'montando' && ($forcar || $rota['ordem_fonte'] !== 'manual')) {
            $comPonto = array_values(array_filter($paradas, static fn (array $p): bool => $p['lat'] !== null));
            $semPonto = array_values(array_filter($paradas, static fn (array $p): bool => $p['lat'] === null));
            $sugestao = SequenciaDaRota::sugerir($comPonto, $this->pontoDaLoja());
            $ids = [...$sugestao['ids'], ...array_column($semPonto, 'id')];
            Banco::transacao(fn (\PDO $pdo) => $this->rotas->reordenar($pdo, (int) $rota['id'], $ids, $sugestao['fonte']));
            $porId = array_column($paradas, null, 'id');
            $paradas = array_map(static fn (int $id): array => $porId[$id], $ids);
        }
        $this->refazerLinha((int) $rota['id'], $paradas);
    }

    /** @return list<array{id: int, lat: ?float, lng: ?float}> as paradas da rota, na ordem, com o ponto do pedido no mapa */
    private function paradasComPonto(int $rotaId): array
    {
        $lista = [];
        foreach ($this->rotas->paradas($rotaId) as $p) {
            $pedido = $this->pedidos->porId($p['pedido_id']);
            $tem = $pedido !== null && $pedido['entrega_lat'] !== null && $pedido['entrega_lng'] !== null;
            $lista[] = ['id' => $p['id'], 'lat' => $tem ? (float) $pedido['entrega_lat'] : null, 'lng' => $tem ? (float) $pedido['entrega_lng'] : null];
        }
        return $lista;
    }

    /**
     * Geocodificação (D150): o pedido que entra na rota sem ponto no mapa (endereço digitado, mapa que não achou na hora do
     * pedido) ganha o ponto pelo endereço escrito, com a mesma busca da taxa por distância (D115: na cidade da loja, nada a
     * mais de 60 km). Só preenche o vazio; não achou, o cartão continua avisando "Sem ponto no mapa".
     */
    private function darPontoPeloEndereco(array $pedido): void
    {
        if ($pedido['entrega_lat'] !== null || trim((string) $pedido['endereco_rua']) === '') {
            return;
        }
        $ponto = (new TaxaDeEntrega())->pontoDoEndereco((string) $pedido['endereco_rua'], (string) $pedido['endereco_numero'], (string) $pedido['endereco_bairro']);
        if ($ponto !== null) {
            $this->pedidos->preencherPonto((int) $pedido['id'], $ponto['lat'], $ponto['lng']);
        }
    }

    /** A linha pelas ruas: loja → clientes com ponto, na ordem → loja. */
    private function refazerLinha(int $rotaId, array $paradas): void
    {
        $pontos = [];
        foreach ($paradas as $p) {
            if ($p['lat'] !== null) {
                $pontos[] = ['lat' => $p['lat'], 'lng' => $p['lng']];
            }
        }
        $loja = $this->pontoDaLoja();
        if ($loja !== null && $pontos !== []) {
            $pontos = [$loja, ...$pontos, $loja];
        }
        $this->rotas->guardarLinha($rotaId, LinhaDaRota::calcular($pontos));
    }

    // ---------- Regras ----------

    /** O pedido pelo QR (o endereço inteiro ou só o código) ou pelo número do dia. */
    private function localizar(array $dados): array
    {
        $codigo = trim((string) ($dados['codigo'] ?? ''));
        $numero = $dados['numero'] ?? null;
        if ($codigo !== '') {
            if (preg_match(self::CODIGO, strtolower($codigo), $m) !== 1) {
                throw new ErroHttp(422, 'qr_invalido', 'Este QR não é de uma comanda da loja. Tente de novo ou digite o número do pedido.');
            }
            $pedido = $this->pedidos->porCodigo($m[1]);
        } elseif (is_int($numero) || (is_string($numero) && ctype_digit(ltrim(trim($numero), '#')))) {
            $pedido = $this->doNumeroDeHoje((int) ltrim(trim((string) $numero), '#'));
        } else {
            throw ErroHttp::validacao(['numero' => 'Leia o QR da comanda ou digite o número do pedido.']);
        }
        if ($pedido === null) {
            throw ErroHttp::naoEncontrado('Não achamos este pedido. Confira o número na comanda.');
        }
        return $pedido;
    }

    /** O número do pedido no dia (D139) só vale para hoje: é o que está escrito em destaque na comanda. */
    private function doNumeroDeHoje(int $numero): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT id FROM pedidos WHERE numero_dia = ? AND criado_em >= ? ORDER BY id DESC LIMIT 1');
        $sql->execute([$numero, Relogio::inicioDoDiaDaLoja()]);
        $id = $sql->fetchColumn();
        return $id === false ? null : $this->pedidos->porId((int) $id);
    }

    private function conferirSePodeEntrar(array $pedido, int $entregadorId): void
    {
        $n = '#' . Comanda::numero($pedido);
        if ($pedido['tipo'] !== 'entrega') {
            throw new ErroHttp(409, 'nao_e_entrega', "O pedido {$n} não é de entrega (é " . ($pedido['tipo'] === 'retirada' ? 'retirada no balcão' : 'do salão') . ').');
        }
        if (($pedido['plataforma']['entrega_da_plataforma'] ?? false) === true) {
            throw new ErroHttp(409, 'entrega_' . $pedido['origem'], "Quem entrega o pedido {$n} é o próprio {$pedido['plataforma']['nome']}.");
        }
        if ($pedido['status'] === 'cancelado') {
            throw new ErroHttp(409, 'pedido_cancelado', "O pedido {$n} foi cancelado.");
        }
        if ($pedido['status'] === 'concluido') {
            throw new ErroHttp(409, 'pedido_entregue', "O pedido {$n} já foi entregue.");
        }
        if (!in_array($pedido['status'], self::PODE_ENTRAR, true)) {
            throw new ErroHttp(409, 'etapa_invalida', "O pedido {$n} não está numa etapa de entrega.");
        }
        $parada = $this->rotas->paradaAtivaDoPedido((int) $pedido['id']);
        if ($parada !== null) {
            if ($parada['entregador_id'] === $entregadorId) {
                throw new ErroHttp(409, 'ja_na_rota', "O pedido {$n} já está na sua rota.");
            }
            throw new ErroHttp(409, 'em_outra_rota', "O pedido {$n} já está na rota de " . self::primeiroNome($parada['entregador_nome']) . '.');
        }
        $marcado = $pedido['entregador_id'] ?? null;
        if ($marcado !== null && (int) $marcado !== $entregadorId) {
            $nome = Banco::conexao()->prepare('SELECT nome FROM usuarios WHERE id = ?');
            $nome->execute([(int) $marcado]);
            throw new ErroHttp(409, 'com_outro_entregador', "O pedido {$n} foi marcado no painel para " . self::primeiroNome($nome->fetchColumn() ?: null) . '. Peça para a loja trocar.');
        }
    }

    private static function rotaComecou(string $mensagem = 'Sua rota já começou: termine as entregas para montar outra.'): ErroHttp
    {
        return new ErroHttp(409, 'rota_em_andamento', $mensagem);
    }

    /** Chave de idempotência do celular: letras, números e hífen, de 8 a 64. */
    private static function chave(mixed $chave): string
    {
        if (!is_string($chave) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $chave) !== 1) {
            throw ErroHttp::validacao(['chave' => 'Falta a chave da ação. Recarregue a tela.']);
        }
        return $chave;
    }

    private static function primeiroNome(mixed $nome): string
    {
        $nome = trim((string) $nome);
        return $nome === '' ? 'outra pessoa' : explode(' ', $nome)[0];
    }

    /**
     * O endereço que o QR da comanda leva ("<site>/e/<codigo>"), ou null quando o pedido não vai com entregador da loja
     * (retirada, salão, entrega feita pelo app, cancelado). O código é o aleatório do pedido: nada de dado pessoal.
     */
    public static function enderecoDoQr(array $pedido): ?string
    {
        if (($pedido['tipo'] ?? '') !== 'entrega' || ($pedido['status'] ?? '') === 'cancelado'
            || (($pedido['plataforma']['entrega_da_plataforma'] ?? false) === true) || preg_match('/^[0-9a-f]{16}$/', (string) ($pedido['codigo'] ?? '')) !== 1) {
            return null;
        }
        return \App\Integrations\WhatsApp\WhatsApp::urlDoSite() . '/e/' . $pedido['codigo'];
    }

    // ---------- O que o entregador vê ----------

    private function rotaCompleta(array $rota): array
    {
        $paradas = $this->rotas->paradas((int) $rota['id']);
        $pedidos = [];
        foreach ($paradas as $p) {
            $pedidos[$p['pedido_id']] = $this->pedidos->porId($p['pedido_id']);
        }
        $linha = $rota['linha_geojson'] === null ? null : json_decode((string) $rota['linha_geojson'], true);
        return [
            'id' => $rota['id'],
            'status' => $rota['status'],
            'criada_em' => $rota['criada_em'],
            'iniciada_em' => $rota['iniciada_em'],
            'retorno_em' => $rota['retorno_em'],
            'ordem_fonte' => $rota['ordem_fonte'],
            // Pelas ruas (OSRM): loja → clientes → loja. null: o app liga os pontos em linha reta.
            'linha' => is_array($linha) ? $linha : null,
            'km_previsto' => $rota['km_previsto'],
            'min_previsto' => $rota['min_previsto'],
            'paradas' => array_values(array_map(static fn (array $p): array => [
                'id' => $p['id'],
                'ordem' => $p['ordem'],
                'status' => $p['status'],
                'concluida_em' => $p['concluida_em'],
                'ocorrencia' => $p['ocorrencia'] === null ? null : ['tipo' => $p['ocorrencia'], 'rotulo' => self::OCORRENCIAS[$p['ocorrencia']] ?? $p['ocorrencia']],
                'observacao' => $p['observacao'],
                'pedido' => $pedidos[$p['pedido_id']] === null ? null : self::resumo($pedidos[$p['pedido_id']]),
            ], $paradas)),
        ];
    }

    /**
     * Tudo o que ajuda a entregar, já escrito para ler na rua (D146): número do dia, cliente e contato, endereço com
     * complemento e ponto de referência, o que cobrar (a maquininha vai junto: cartão e Pix são cobrados na porta) e os itens.
     */
    public static function resumo(array $pedido): array
    {
        $app = is_array($pedido['plataforma'] ?? null) ? $pedido['plataforma'] : null;
        $fone = (string) ($app['telefone'] ?? '') !== '' ? (string) $app['telefone'] : (string) $pedido['cliente_telefone'];
        $digitos = preg_replace('/\D/', '', $fone) ?? '';
        $rua = trim((string) $pedido['endereco_rua']);
        $numero = trim((string) $pedido['endereco_numero']);
        $bairro = trim((string) $pedido['endereco_bairro']);
        return [
            'id' => (int) $pedido['id'],
            'numero' => Comanda::numero($pedido),
            'status' => $pedido['status'],
            'status_rotulo' => PedidoService::ROTULOS[$pedido['status']] ?? $pedido['status'],
            'origem' => $pedido['origem'],
            'app' => $app['nome'] ?? null,   // pedido de app: telefone mascarado (sem botão de WhatsApp) e localizador do app
            'cliente' => [
                'nome' => (string) $pedido['cliente_nome'],
                'telefone' => $digitos,
                'telefone_texto' => $digitos === '' ? '' : Comanda::telefone($digitos),
                'localizador' => $app['localizador'] ?? null,   // o app mascara o telefone: o localizador completa a ligação
            ],
            'endereco' => [
                'linha1' => trim($rua . ($numero !== '' ? ', ' . $numero : '')),
                'bairro' => $bairro,
                'complemento' => trim((string) $pedido['endereco_complemento']),
                'referencia' => trim((string) $pedido['endereco_referencia']),
            ],
            'ponto' => $pedido['entrega_lat'] !== null && $pedido['entrega_lng'] !== null
                ? ['lat' => (float) $pedido['entrega_lat'], 'lng' => (float) $pedido['entrega_lng']] : null,
            'distancia_km' => $pedido['entrega_km'] === null ? null : round((float) $pedido['entrega_km'], 1),
            'cobranca' => self::cobranca($pedido, $app),
            'itens' => array_values(array_map(static fn (array $i): string => $i['quantidade'] . 'x ' . Avisos::nomeDoItem($i), $pedido['itens'] ?? [])),
            'observacoes' => trim(str_replace(PedidoService::TAXA_A_CONFIRMAR, '', (string) $pedido['observacoes'])),
            'taxa_a_confirmar' => str_starts_with((string) $pedido['observacoes'], PedidoService::TAXA_A_CONFIRMAR),
        ];
    }

    /** O que cobrar na porta, em uma frase. A maquininha vai com o entregador (cartão e Pix na porta, decidido em 11/12). */
    private static function cobranca(array $pedido, ?array $app): array
    {
        $total = (int) $pedido['total_centavos'];
        if ($app !== null) {
            if ($app['pago_online'] ?? false) {
                return ['forma' => 'pago', 'valor_centavos' => 0, 'troco_centavos' => null, 'texto' => "Pago pelo {$app['nome']}: não cobrar", 'app' => $app['nome']];
            }
            $total = (int) ($app['a_cobrar_centavos'] ?? $total);
        }
        $valor = 'R$ ' . number_format($total / 100, 2, ',', '.');
        return match ($pedido['pagamento']) {
            'dinheiro' => self::emDinheiro($total, $pedido['troco_para_centavos'] === null ? null : (int) $pedido['troco_para_centavos'], $valor),
            'cartao' => ['forma' => 'cartao', 'valor_centavos' => $total, 'troco_centavos' => null, 'cartao_tipo' => self::tipoDoCartao($pedido),
                'texto' => 'Cobrar ' . $valor . ' no cartão' . match (self::tipoDoCartao($pedido)) { 'credito' => ' de crédito', 'debito' => ' de débito', default => '' } . ' (leve a maquininha)'],
            'pix' => ['forma' => 'pix', 'valor_centavos' => $total, 'troco_centavos' => null, 'texto' => "Cobrar {$valor} no Pix, pela maquininha"],
            default => ['forma' => (string) $pedido['pagamento'], 'valor_centavos' => $total, 'troco_centavos' => null, 'texto' => "Cobrar {$valor}"],
        };
    }

    /** Crédito ou débito (D149): a maquininha precisa saber. Pedido antigo ou do bot do WhatsApp vem sem o tipo. */
    private static function tipoDoCartao(array $pedido): ?string
    {
        $tipo = $pedido['cartao_tipo'] ?? null;
        return in_array($tipo, ['credito', 'debito'], true) ? $tipo : null;
    }

    private static function emDinheiro(int $total, ?int $trocoPara, string $valor): array
    {
        if ($trocoPara === null || $trocoPara <= $total) {
            return ['forma' => 'dinheiro', 'valor_centavos' => $total, 'troco_centavos' => null, 'texto' => "Cobrar {$valor} em dinheiro (sem troco)"];
        }
        $troco = $trocoPara - $total;
        return ['forma' => 'dinheiro', 'valor_centavos' => $total, 'troco_centavos' => $troco,
            'texto' => "Cobrar {$valor} em dinheiro. Troco para R$ " . number_format($trocoPara / 100, 2, ',', '.')
                . ': levar R$ ' . number_format($troco / 100, 2, ',', '.')];
    }
}
