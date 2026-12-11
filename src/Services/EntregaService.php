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
 *
 * Toda operação é da pessoa logada: a rota é sempre a dela (nunca vem um id de rota do navegador).
 */
final class EntregaService
{
    /** Pedido nessas etapas pode entrar numa rota (o motoboy pode pegar o saco antes de a cozinha marcar "Pronto" no quadro). */
    private const PODE_ENTRAR = ['novo', 'em_preparo', 'pronto', 'saiu_entrega'];

    /** O QR da comanda leva "<site>/e/<codigo>"; o código do pedido tem 16 letras de 0 a f. */
    private const CODIGO = '/(?:^|\/e\/)([0-9a-f]{16})(?:[\/?#]|$)/';

    public function __construct(
        private readonly RotaRepository $rotas = new RotaRepository(),
        private readonly PedidoRepository $pedidos = new PedidoRepository(),
    ) {}

    /** Tela inicial: quem é, o estado, os números do dia e a rota aberta com as paradas. */
    public function inicio(array $usuario): array
    {
        $id = (int) $usuario['id'];
        $rota = $this->rotas->abertaDe($id);
        return [
            'entregador' => ['id' => $id, 'nome' => (string) $usuario['nome']],
            'estado' => $rota !== null && $rota['status'] !== 'montando' ? 'em_rota' : ($this->rotas->disponivel($id) ? 'disponivel' : 'indisponivel'),
            'numeros' => $this->rotas->numerosDoDia($id),
            'rota' => $rota === null ? null : $this->rotaCompleta($rota),
        ];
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
        return $this->inicio($usuario);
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
        if (($pedido['ifood']['entregue_por'] ?? '') === 'IFOOD') {
            throw new ErroHttp(409, 'entrega_ifood', "Quem entrega o pedido {$n} é o próprio iFood.");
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
     * (retirada, salão, entrega feita pelo iFood, cancelado). O código é o aleatório do pedido: nada de dado pessoal.
     */
    public static function enderecoDoQr(array $pedido): ?string
    {
        if (($pedido['tipo'] ?? '') !== 'entrega' || ($pedido['status'] ?? '') === 'cancelado'
            || (($pedido['ifood']['entregue_por'] ?? '') === 'IFOOD') || preg_match('/^[0-9a-f]{16}$/', (string) ($pedido['codigo'] ?? '')) !== 1) {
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
        return [
            'id' => $rota['id'],
            'status' => $rota['status'],
            'criada_em' => $rota['criada_em'],
            'iniciada_em' => $rota['iniciada_em'],
            'paradas' => array_values(array_map(static fn (array $p): array => [
                'id' => $p['id'],
                'ordem' => $p['ordem'],
                'status' => $p['status'],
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
        $ifood = is_array($pedido['ifood'] ?? null) ? $pedido['ifood'] : null;
        $fone = (string) ($ifood['telefone'] ?? '') !== '' ? (string) $ifood['telefone'] : (string) $pedido['cliente_telefone'];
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
            'cliente' => [
                'nome' => (string) $pedido['cliente_nome'],
                'telefone' => $digitos,
                'telefone_texto' => $digitos === '' ? '' : Comanda::telefone($digitos),
                'localizador' => $ifood['localizador'] ?? null,   // o iFood mascara o telefone: o localizador completa a ligação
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
            'cobranca' => self::cobranca($pedido, $ifood),
            'itens' => array_values(array_map(static fn (array $i): string => $i['quantidade'] . 'x ' . Avisos::nomeDoItem($i), $pedido['itens'] ?? [])),
            'observacoes' => trim(str_replace(PedidoService::TAXA_A_CONFIRMAR, '', (string) $pedido['observacoes'])),
            'taxa_a_confirmar' => str_starts_with((string) $pedido['observacoes'], PedidoService::TAXA_A_CONFIRMAR),
        ];
    }

    /** O que cobrar na porta, em uma frase. A maquininha vai com o entregador (cartão e Pix na porta, decidido em 11/12). */
    private static function cobranca(array $pedido, ?array $ifood): array
    {
        $total = (int) $pedido['total_centavos'];
        if ($ifood !== null) {
            if ($ifood['pago_online'] ?? false) {
                return ['forma' => 'pago', 'valor_centavos' => 0, 'troco_centavos' => null, 'texto' => 'Pago pelo iFood: não cobrar'];
            }
            $total = (int) ($ifood['a_cobrar_centavos'] ?? $total);
        }
        $valor = 'R$ ' . number_format($total / 100, 2, ',', '.');
        return match ($pedido['pagamento']) {
            'dinheiro' => self::emDinheiro($total, $pedido['troco_para_centavos'] === null ? null : (int) $pedido['troco_para_centavos'], $valor),
            'cartao' => ['forma' => 'cartao', 'valor_centavos' => $total, 'troco_centavos' => null, 'texto' => "Cobrar {$valor} no cartão (leve a maquininha)"],
            'pix' => ['forma' => 'pix', 'valor_centavos' => $total, 'troco_centavos' => null, 'texto' => "Cobrar {$valor} no Pix, pela maquininha"],
            default => ['forma' => (string) $pedido['pagamento'], 'valor_centavos' => $total, 'troco_centavos' => null, 'texto' => "Cobrar {$valor}"],
        };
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
