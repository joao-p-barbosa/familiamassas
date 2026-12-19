<?php
declare(strict_types=1);

namespace App\Integrations\Food99;

use App\Core\Banco;
use App\Core\Relogio;
use App\Repositories\ConfigRepository;
use App\Repositories\PedidoRepository;
use App\Services\PedidoService;

/**
 * Integração com a 99Food (docs/99FOOD.md). O pedido feito no app da 99Food chega por webhook e vai entrar no mesmo Kanban
 * dos outros (origem "99food"), como o do iFood.
 *
 *   1. Webhook (D169): confere a assinatura, grava o evento uma vez só (o id é o hash do corpo, D166) e responde errno 0 na
 *      hora. Nada pesado roda dentro da resposta (a 99Food espera no máximo 6 s e reenvia o que não recebe errno 0).
 *   2. Token da loja (D169): guardado com a validade, renovado sozinho quando vence, respeitando os limites da 99Food.
 *   3. Ciclo (D170): o processo de fundo (bin/ifood.php) e, de reserva, a consulta de pedidos do painel processam os eventos
 *      gravados: orderNew vira pedido no Kanban (e é confirmado, se a confirmação automática estiver ligada), cancelamento e
 *      conclusão movem o quadro, e as etapas do quadro voltam para a 99Food por uma fila com novas tentativas.
 */
final class Food99
{
    /** O link de autorização da 99Food vale 7 dias; a tela gera outro um dia antes. */
    private const LINK_VALE_S = 6 * 86400;

    /** Renovação do token que falhou: espera 2 minutos (a renovação da 99Food tem 2 minutos de "esfriamento"). */
    private const ESPERA_APOS_FALHA_S = 120;

    /** Sem confirmar em 5 minutos depois do orderNew, a 99Food cancela o pedido sozinha. */
    public const PRAZO_CONFIRMACAO_MIN = 5;

    /** De quanto em quanto tempo o ciclo roda (o webhook já gravou; aqui só se processa). */
    private const INTERVALO_CICLO_S = 4;

    private const TENTATIVAS = 5;

    /** Evento que deu erro ao ser processado volta para a fila por até 10 minutos (banco fora do ar, por exemplo). */
    private const PRAZO_EVENTO_S = 600;

    /** delivery_type da 99Food */
    public const RETIRADA = 0;
    public const ENTREGA_DA_99 = 1;
    public const ENTREGA_DA_LOJA = 2;

    /** status do pedido na 99Food (Get Order Details). Os 9xx são todos cancelamento. */
    public const ROTULOS_STATUS = [
        100 => 'Novo na 99Food', 200 => 'Confirmado', 400 => 'A caminho do cliente', 500 => 'Entregador no destino', 600 => 'Concluído',
    ];
    public const CANCELADO = 900;

    /** pay_channel da 99Food */
    private const CANAIS = [
        110 => 'Cupom', 120 => 'Carteira 99Food', 150 => 'Cartão', 153 => 'Dinheiro', 154 => 'Maquininha na entrega', 190 => '99Pay', 2008 => 'Promoção',
    ];

    /** Eventos que a loja resolve no app da 99Food: o cartão e o detalhe avisam. */
    private const ALERTAS = [
        'orderPartialCancel' => 'Parte do pedido foi cancelada. Confira os itens no app da 99Food.',
        'orderCancelApply' => 'O cliente pediu para cancelar. Responda no app da 99Food em até 5 minutos.',
        'orderRefundApply' => 'O cliente pediu reembolso. Responda no app da 99Food.',
    ];

    public function __construct(
        private readonly Food99Api $api = new Food99Api(),
        private readonly ConfigRepository $config = new ConfigRepository(),
        private readonly PedidoRepository $pedidos = new PedidoRepository(),
    ) {}

    // =====================================================================================================================
    // Conexão
    // =====================================================================================================================

    /** @return array<string,mixed> a linha única de food99_conexao (criada na primeira vez) */
    public function conexao(): array
    {
        $pdo = Banco::conexao();
        $linha = $pdo->query('SELECT * FROM food99_conexao WHERE id = 1')->fetch();
        if ($linha) {
            return $linha;
        }
        try {
            $pdo->prepare("INSERT INTO food99_conexao (id, estado, atualizado_em) VALUES (1, 'desconectado', ?)")->execute([Relogio::agora()]);
        } catch (\PDOException) {
            // outro processo criou ao mesmo tempo
        }
        return $pdo->query('SELECT * FROM food99_conexao WHERE id = 1')->fetch();
    }

    /** @param array<string,?string> $campos */
    private function gravarConexao(array $campos): void
    {
        $this->conexao();
        $campos['atualizado_em'] = Relogio::agora();
        $sets = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($campos)));
        Banco::conexao()->prepare("UPDATE food99_conexao SET {$sets} WHERE id = 1")->execute(array_values($campos));
    }

    private function registrarErro(string $erro): void
    {
        error_log('[99food] ' . $erro);
        $this->gravarConexao(['ultimo_erro' => mb_substr($erro, 0, 300), 'ultimo_erro_em' => Relogio::agora()]);
    }

    /**
     * O código da loja ligada (app_shop_id). Vem da 99Food no webhook shopBindStatus, quando o superadministrador da loja
     * autoriza o aplicativo pelo link (D173). Vazio: nenhuma loja ligada.
     */
    public function appShopId(): string
    {
        return (string) ($this->conexao()['app_shop_id'] ?? '');
    }

    // =====================================================================================================================
    // Token da loja
    // =====================================================================================================================

    /**
     * Token válido da loja, ou null (sem credenciais, esperando um limite ou a 99Food recusou).
     * Vencido: renova (GET refresh) e o token novo vem no próximo get, que só pode sair 30 s depois do anterior. Enquanto isso
     * as ações ficam na fila (Etapa 4), que tenta de novo sem travar o Kanban.
     */
    public function token(): ?string
    {
        if (!Food99Api::configurada() || $this->appShopId() === '') {
            return null;
        }
        $c = $this->conexao();
        if (($c['auth_token'] ?? '') !== '' && ($c['token_expira_em'] ?? '') > Relogio::agora()) {
            return (string) $c['auth_token'];
        }
        if (time() < (int) $this->config->get('food99_token_espera_ate', '0')) {
            return null;
        }
        $loja = $this->appShopId();
        $r = $this->api->pegarToken($loja);
        if ($r['limitado']) {
            return null;
        }
        $dados = is_array($r['dados']) ? $r['dados'] : [];
        $token = (string) ($dados['auth_token'] ?? '');
        $expira = (int) ($dados['token_expiration_time'] ?? 0);
        if ($r['ok'] && $token !== '' && $expira > time()) {
            $this->gravarConexao([
                'estado' => 'conectado', 'auth_token' => $token, 'token_expira_em' => gmdate('Y-m-d H:i:s', $expira),
                'app_shop_id' => $loja, 'ultimo_erro' => null,
            ]);
            return $token;
        }
        if ($r['errno'] === Food99Api::ERRNO_TOKEN_VENCIDO || ($r['ok'] && $token !== '')) {
            // Vencido: pede a renovação. O get seguinte (30 s depois, pelo limite) traz o token novo.
            $renovado = $this->api->renovarToken($loja);
            if (!$renovado['ok'] && !$renovado['limitado']) {
                $this->falhouToken('A renovação do token falhou: ' . $renovado['erro'], $renovado['request_id']);
            }
            return null;
        }
        $this->falhouToken($r['ok'] ? 'A 99Food não devolveu o token da loja.' : 'O token da loja falhou: ' . $r['erro'], $r['request_id']);
        if (in_array($r['errno'], [10100, 10101, 14103, 14105, 14106], true)) {
            $this->gravarConexao(['estado' => 'erro', 'auth_token' => null, 'token_expira_em' => null]);
        }
        return null;
    }

    /** A 99Food disse que o token não vale mais (errno 10102 numa ação): o próximo token() pede outro. */
    public function tokenRecusado(): void
    {
        $this->gravarConexao(['token_expira_em' => '2000-01-01 00:00:00']);
    }

    private function falhouToken(string $erro, string $requestId): void
    {
        $this->config->salvar(['food99_token_espera_ate' => (string) (time() + self::ESPERA_APOS_FALHA_S)]);
        $this->registrarErro($erro . ($requestId !== '' ? " (requestId {$requestId})" : ''));
    }

    // =====================================================================================================================
    // Webhook
    // =====================================================================================================================

    /**
     * POST /webhook/99food. Confere a assinatura, grava o evento uma vez só e responde. A 99Food espera {"errno":0,"errmsg":"ok"}
     * em até 6 s; sem isso, reenvia. Assinatura errada (ou sem App Secret para conferir): 401 e nada é gravado.
     * Banco fora do ar: 500 com errno 1, para a 99Food mandar de novo.
     * @return array{status:int, corpo:array{errno:int, errmsg:string}, evento:?string, repetido:bool}
     */
    public function receberWebhook(string $corpo, string $assinatura): array
    {
        if (!Food99Api::assinaturaValida($corpo, $assinatura, Food99Api::credenciais()['secret'])) {
            return ['status' => 401, 'corpo' => ['errno' => 401, 'errmsg' => 'invalid sign'], 'evento' => null, 'repetido' => false];
        }
        $dados = Food99Api::lerJson($corpo) ?? [];
        $tipo = is_string($dados['type'] ?? null) && $dados['type'] !== '' ? mb_substr($dados['type'], 0, 60) : 'desconhecido';
        $pedido = is_array($dados['data'] ?? null) ? (string) ($dados['data']['order_id'] ?? '') : '';
        $pedido = Food99Api::idValido($pedido) ? $pedido : '';
        // A 99Food não manda id de evento e reenvia o mesmo corpo: o hash do corpo é o id (D166).
        $id = hash('sha256', $corpo);
        try {
            $repetido = !$this->gravarEvento($id, $tipo, $pedido, $corpo);
            $this->gravarConexao(['ultimo_webhook_em' => Relogio::agora()]);
        } catch (\Throwable $e) {
            error_log('[99food] webhook não gravado: ' . $e->getMessage());
            return ['status' => 500, 'corpo' => ['errno' => 1, 'errmsg' => 'try again'], 'evento' => null, 'repetido' => false];
        }
        return ['status' => 200, 'corpo' => ['errno' => 0, 'errmsg' => 'ok'], 'evento' => $id, 'repetido' => $repetido];
    }

    /** true = gravou agora; false = o mesmo evento já estava gravado (reenvio da 99Food). */
    private function gravarEvento(string $id, string $tipo, string $pedido, string $corpo): bool
    {
        $pdo = Banco::conexao();
        $existe = $pdo->prepare('SELECT 1 FROM food99_eventos WHERE id = ?');
        $existe->execute([$id]);
        if ($existe->fetchColumn() !== false) {
            return false;
        }
        try {
            $pdo->prepare('INSERT INTO food99_eventos (id, tipo, food99_pedido, recebido_em, corpo) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $tipo, $pedido, Relogio::agora(), $corpo]);
        } catch (\PDOException $e) {
            $existe->execute([$id]);
            if ($existe->fetchColumn() !== false) {
                return false;   // outro processo gravou o mesmo reenvio ao mesmo tempo
            }
            throw $e;
        }
        return true;
    }

    // =====================================================================================================================
    // Ciclo: eventos gravados pelo webhook e ações pendentes
    // =====================================================================================================================

    /**
     * Roda o ciclo se já deu a hora (no máximo um a cada 4 s, em qualquer número de processos: a trava é no banco).
     * Nunca lança erro: o painel e o processo de fundo (que também cuida do iFood) seguem mesmo com a 99Food fora do ar.
     * @return array{rodou:bool, eventos:int, pedidos:int, acoes:int}
     */
    public function cicloSeHora(): array
    {
        $nada = ['rodou' => false, 'eventos' => 0, 'pedidos' => 0, 'acoes' => 0];
        try {
            if (!$this->temTrabalho()) {
                return $nada;
            }
            $this->conexao();
            $agora = Relogio::agora();
            $sql = Banco::conexao()->prepare('UPDATE food99_conexao SET proximo_ciclo_em = ? WHERE id = 1 AND (proximo_ciclo_em IS NULL OR proximo_ciclo_em <= ?)');
            $sql->execute([gmdate('Y-m-d H:i:s', time() + self::INTERVALO_CICLO_S), $agora]);
            if ($sql->rowCount() !== 1) {
                return $nada;
            }
            return ['rodou' => true] + $this->ciclo();
        } catch (\Throwable $e) {
            error_log('[99food] ciclo: ' . $e->getMessage());
            return $nada;
        }
    }

    /** @return array{eventos:int, pedidos:int, acoes:int} */
    public function ciclo(): array
    {
        [$eventos, $novos] = $this->processarEventos(20);
        return ['eventos' => $eventos, 'pedidos' => $novos, 'acoes' => $this->processarAcoes(10), 'valores' => $this->buscarValorDoEntregador(3)];
    }

    private function temTrabalho(): bool
    {
        $pdo = Banco::conexao();
        return (int) $pdo->query('SELECT COUNT(*) FROM food99_eventos WHERE processado_em IS NULL')->fetchColumn() > 0
            || (int) $pdo->query("SELECT COUNT(*) FROM food99_acoes WHERE estado = 'pendente'")->fetchColumn() > 0
            || $this->esperandoValor(1) !== [];
    }

    /** Intervalo mínimo entre duas consultas do mesmo pedido (Get Order Details aceita 10 a cada 10 s, para a loja toda). */
    public const CONSULTA_VALOR_S = 60;

    /**
     * Pedidos da entrega da 99Food pagos em dinheiro que ainda não têm o valor que o entregador paga à loja (shop_paid_money),
     * em andamento e não consultados no último minuto.
     * @return list<array<string,mixed>>
     */
    private function esperandoValor(int $limite): array
    {
        $sql = Banco::conexao()->prepare("SELECT f.pedido_id, f.food99_id, f.dados FROM food99_pedidos f JOIN pedidos p ON p.id = f.pedido_id
            WHERE f.tipo_entrega = ? AND f.pago_online = 0 AND f.a_cobrar_centavos = 0 AND f.simulado = 0 AND f.status_food99 < 600
              AND p.status NOT IN ('concluido', 'cancelado') AND f.atualizado_em <= ? ORDER BY f.pedido_id LIMIT " . max(1, $limite));
        $sql->execute([self::ENTREGA_DA_99, gmdate('Y-m-d H:i:s', time() - self::CONSULTA_VALOR_S)]);
        return $sql->fetchAll();
    }

    /**
     * Entrega da 99Food em dinheiro: o shop_paid_money só vem depois que a 99Food chama o entregador, e a 99Food recomenda
     * consultar o pedido (Get Order Details) para pegá-lo. Chegando, o pedido guardado, o valor e o texto do pagamento mudam e
     * o cartão mostra "Receber R$ X do entregador". @return int quantos pedidos ganharam o valor
     */
    public function buscarValorDoEntregador(int $limite): int
    {
        $lista = $this->esperandoValor($limite);
        if ($lista === []) {
            return 0;
        }
        $token = $this->token();
        if ($token === null) {
            return 0;
        }
        $achou = 0;
        foreach ($lista as $f) {
            $pedidoId = (int) $f['pedido_id'];
            $r = $this->api->detalhe($token, (string) $f['food99_id']);
            if (!$r['ok']) {
                if ($r['errno'] === Food99Api::ERRNO_TOKEN_VENCIDO) {
                    $this->tokenRecusado();
                    return $achou;
                }
                $this->atualizar($pedidoId, []);   // espera o próximo minuto
                continue;
            }
            $d = is_array($r['dados']) ? $r['dados'] : [];
            $d = is_array($d['order_info'] ?? null) ? $d['order_info'] : $d;
            $valor = $d['price']['shop_paid_money'] ?? null;
            if (!is_numeric($valor) || (int) $valor <= 0) {
                $this->atualizar($pedidoId, []);
                continue;
            }
            $o = Food99Api::lerJson((string) $f['dados']) ?? [];
            $o['price'] = is_array($o['price'] ?? null) ? $o['price'] : [];
            $o['price']['shop_paid_money'] = (int) $valor;
            [, , $extra] = self::converter($o);
            $this->atualizar($pedidoId, [
                'dados' => json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'a_cobrar_centavos' => $extra['a_cobrar_centavos'],
                'pagamento_texto' => mb_substr((string) $extra['pagamento_texto'], 0, 200),
            ]);
            $this->tocarPedido($pedidoId);
            $achou++;
        }
        return $achou;
    }

    /**
     * Processa os eventos ainda não processados, na ordem em que chegaram. Cada um é travado antes (um processo por evento).
     * Erro inesperado: o evento volta para a fila por até 10 minutos e depois fica registrado como erro.
     * @return array{0:int, 1:int} [eventos processados, pedidos criados]
     */
    public function processarEventos(int $limite): array
    {
        $pdo = Banco::conexao();
        $lista = $pdo->query('SELECT id, tipo, corpo, recebido_em FROM food99_eventos WHERE processado_em IS NULL ORDER BY recebido_em, id LIMIT ' . max(1, $limite))->fetchAll();
        $feitos = 0;
        $novos = 0;
        foreach ($lista as $evento) {
            $trava = $pdo->prepare('UPDATE food99_eventos SET processado_em = ? WHERE id = ? AND processado_em IS NULL');
            $trava->execute([Relogio::agora(), $evento['id']]);
            if ($trava->rowCount() !== 1) {
                continue;
            }
            try {
                $resultado = $this->processarEvento((string) $evento['tipo'], Food99Api::lerJson((string) $evento['corpo']) ?? []);
            } catch (\Throwable $e) {
                error_log("[99food] evento {$evento['tipo']} {$evento['id']}: " . $e->getMessage());
                $desiste = $evento['recebido_em'] < gmdate('Y-m-d H:i:s', time() - self::PRAZO_EVENTO_S);
                $pdo->prepare('UPDATE food99_eventos SET processado_em = ?, resultado = ? WHERE id = ?')
                    ->execute([$desiste ? Relogio::agora() : null, mb_substr('erro: ' . $e->getMessage(), 0, 200), $evento['id']]);
                if ($desiste) {
                    $this->registrarErro("Evento {$evento['tipo']} não processado: " . $e->getMessage());
                }
                continue;
            }
            $pdo->prepare('UPDATE food99_eventos SET resultado = ? WHERE id = ?')->execute([$resultado, $evento['id']]);
            $feitos++;
            $novos += $resultado === 'pedido_criado' ? 1 : 0;
        }
        return [$feitos, $novos];
    }

    /** @param array<string,mixed> $dados o corpo do webhook */
    private function processarEvento(string $tipo, array $dados): string
    {
        $data = is_array($dados['data'] ?? null) ? $dados['data'] : [];
        if ($tipo === 'shopStatus') {
            $status = (int) ($data['biz_status'] ?? 0);
            $this->gravarConexao(['status_loja' => match ($status) { 1 => 'aberta', 2 => 'fechada', default => (string) $status }]);
            return 'loja_' . $status;
        }
        if ($tipo === 'shopBindStatus') {
            // O superadministrador autorizou (ou desfez) pelo link da 99Food. Sem loja ligada, a primeira que chega vira a loja.
            $lojas = array_values(array_filter(array_map(static fn (mixed $l): string => is_scalar($l) ? trim((string) $l) : '',
                is_array($data['appShopIDList'] ?? null) ? $data['appShopIDList'] : [])));
            $minha = $this->appShopId();
            $ligada = ($data['bindStatus'] ?? '') === 'bind';
            if ($ligada && $minha === '' && $lojas !== [] && mb_strlen($lojas[0]) <= 100) {
                $this->gravarConexao(['app_shop_id' => $lojas[0], 'estado' => 'conectado', 'auth_token' => null, 'token_expira_em' => null, 'status_loja' => null, 'ultimo_erro' => null]);
                $this->config->salvar(['food99_link' => '', 'food99_link_em' => '0', 'food99_token_espera_ate' => '0']);
                $this->token();   // já pede o token da loja nova
                return 'loja_ligada';
            }
            if ($minha === '' || !in_array($minha, $lojas, true)) {
                return 'outra_loja';
            }
            if ($ligada) {
                $this->gravarConexao(['estado' => 'conectado']);
                return 'loja_ligada';
            }
            $this->soltarLoja();
            return 'loja_desligada';
        }
        $pedido99 = (string) ($data['order_id'] ?? '');
        if (!Food99Api::idValido($pedido99)) {
            return str_starts_with($tipo, 'order') ? 'sem_pedido' : 'ignorado';
        }
        if ($tipo === 'orderNew') {
            if (!is_array($data['order_info'] ?? null)) {
                return 'sem_dados';
            }
            return $this->importar($data['order_info'])['novo'] ? 'pedido_criado' : 'ja_importado';
        }
        $local = $this->porFood99Id($pedido99);
        if ($local === null) {
            return 'pedido_desconhecido';   // pedido anterior à integração (ou de outra loja)
        }
        $pedidoId = (int) $local['pedido_id'];
        $pedido = $this->pedidos->porId($pedidoId);
        $aberto = $pedido !== null && !in_array($pedido['status'], PedidoRepository::ENCERRADOS, true);
        switch ($tipo) {
            case 'orderConfirm':
                // Confirmado pelo app da loja (modo B-App & OpenAPI) ou pela nossa chamada: a confirmação pendente não precisa mais sair.
                $this->marcarAcoesFeitas($pedidoId, ['confirmar']);
                $this->atualizar($pedidoId, ['confirmado_em' => $local['confirmado_em'] ?? Relogio::agora()]
                    + ((int) $local['status_food99'] < 200 ? ['status_food99' => 200] : []));
                break;
            case 'orderReady':
                $this->marcarAcoesFeitas($pedidoId, ['confirmar', 'pronto']);
                if ($aberto) {
                    $this->acompanhar($pedido, $pedido['tipo'] === 'retirada' ? 'aguardando_retirada' : 'pronto');
                }
                break;
            case 'orderCancel':
                $this->atualizar($pedidoId, ['status_food99' => self::CANCELADO]);
                Banco::conexao()->prepare("UPDATE food99_acoes SET estado = 'falhou', erro = 'Pedido cancelado na 99Food' WHERE pedido_id = ? AND estado = 'pendente'")->execute([$pedidoId]);
                if ($aberto) {
                    $this->pedidos->mudarStatus($pedidoId, $pedido['status'], 'cancelado', 'Cancelado na 99Food', null);
                    return 'cancelado';
                }
                break;
            case 'orderFinish':
                $this->atualizar($pedidoId, ['status_food99' => 600]);
                if ($aberto) {
                    $this->pedidos->mudarStatus($pedidoId, $pedido['status'], 'concluido', null, null);
                    return 'concluido';
                }
                break;
            default:
                if (!isset(self::ALERTAS[$tipo])) {
                    return 'ignorado';
                }
        }
        $this->tocarPedido($pedidoId);
        return 'status_' . $tipo;
    }

    /** A 99Food (ou o app da loja) avançou o pedido: o quadro acompanha, só para frente e sem avisar a 99Food de volta. */
    private function acompanhar(array $pedido, string $alvo): void
    {
        $fluxo = PedidoService::FLUXOS[$pedido['tipo']] ?? [];
        $de = array_search($pedido['status'], $fluxo, true);
        $para = array_search($alvo, $fluxo, true);
        if ($de !== false && $para !== false && $para > $de) {
            $this->pedidos->mudarStatus((int) $pedido['id'], $pedido['status'], $alvo, null, null);
        }
    }

    /** @param list<string> $acoes */
    private function marcarAcoesFeitas(int $pedidoId, array $acoes): void
    {
        $marcas = implode(', ', array_fill(0, count($acoes), '?'));
        Banco::conexao()->prepare("UPDATE food99_acoes SET estado = 'feita', feita_em = ?, erro = 'Feito pelo app da 99Food'
                                   WHERE pedido_id = ? AND estado = 'pendente' AND acao IN ({$marcas})")
            ->execute([Relogio::agora(), $pedidoId, ...$acoes]);
    }

    private function tocarPedido(int $pedidoId): void
    {
        Banco::conexao()->prepare('UPDATE pedidos SET atualizado_em = ? WHERE id = ?')->execute([Relogio::agora(), $pedidoId]);
    }

    /** @return array<string,mixed>|null */
    private function porFood99Id(string $food99Id): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT * FROM food99_pedidos WHERE food99_id = ?');
        $sql->execute([$food99Id]);
        return $sql->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    private function doPedido(int $pedidoId): ?array
    {
        $sql = Banco::conexao()->prepare('SELECT * FROM food99_pedidos WHERE pedido_id = ?');
        $sql->execute([$pedidoId]);
        return $sql->fetch() ?: null;
    }

    /** @param array<string,mixed> $campos */
    private function atualizar(int $pedidoId, array $campos): void
    {
        $campos['atualizado_em'] = Relogio::agora();
        $sets = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($campos)));
        Banco::conexao()->prepare("UPDATE food99_pedidos SET {$sets} WHERE pedido_id = ?")->execute([...array_values($campos), $pedidoId]);
    }

    // =====================================================================================================================
    // Pedido da 99Food → pedido do Kanban
    // =====================================================================================================================

    /**
     * Converte o order_info (orderNew ou Get Order Details) num pedido nosso, na mesma transação do registro da 99Food. O mesmo
     * order_id nunca entra duas vezes. Com a confirmação automática (padrão), a confirmação sai na hora, pela fila.
     * @param array<string,mixed> $o
     * @return array{id:int, codigo:string, novo:bool}
     */
    public function importar(array $o, bool $simulado = false): array
    {
        $food99Id = (string) ($o['order_id'] ?? '');
        if (!Food99Api::idValido($food99Id)) {
            throw new \InvalidArgumentException('Pedido da 99Food sem order_id.');
        }
        $existente = $this->porFood99Id($food99Id);
        if ($existente !== null) {
            return ['id' => (int) $existente['pedido_id'], 'codigo' => '', 'novo' => false];
        }
        [$pedido, $itens, $extra] = self::converter($o);
        $agora = Relogio::agora();
        try {
            $criado = Banco::transacao(function (\PDO $pdo) use ($pedido, $itens, $extra, $o, $food99Id, $simulado, $agora): array {
                $criado = $this->pedidos->inserir($pdo, $pedido, $itens);
                $pdo->prepare('INSERT INTO food99_pedidos (pedido_id, food99_id, numero, shop_id, tipo_entrega, pago_online, pagamento_texto, a_cobrar_centavos,
                                 telefone, codigo_coleta, status_food99, confirmado_em, simulado, dados, criado_em, atualizado_em)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)')
                    ->execute([
                        $criado['id'], $food99Id, $extra['numero'], $extra['shop_id'], $extra['tipo_entrega'], $extra['pago_online'] ? 1 : 0,
                        $extra['pagamento_texto'], $extra['a_cobrar_centavos'], $extra['telefone'], $extra['codigo_coleta'], 100, $simulado ? 1 : 0,
                        json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $agora, $agora,
                    ]);
                return $criado;
            });
        } catch (\PDOException $e) {
            $existente = $this->porFood99Id($food99Id);   // corrida com outro processo: o pedido já entrou
            if ($existente !== null) {
                return ['id' => (int) $existente['pedido_id'], 'codigo' => '', 'novo' => false];
            }
            throw $e;
        }
        if ($this->config->get('food99_confirmar_auto', '1') === '1') {
            $this->enfileirar($criado['id'], 'confirmar');
            $this->processarAcoes(3);
        }
        return $criado + ['novo' => true];
    }

    /**
     * Os valores da 99Food já vêm em centavos (inteiros). O preço que vale é o da 99Food: foi o que o cliente pagou.
     * Itens com o preço cheio (total_price, sem promoção); as promoções aparecem à parte, como cupons, e o total é o pago.
     * @param array<string,mixed> $o
     * @return array{0: array<string,mixed>, 1: list<array<string,mixed>>, 2: array<string,mixed>}
     */
    public static function converter(array $o): array
    {
        $texto = static fn (mixed $v, int $max): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $inteiro = static fn (mixed $v): int => is_numeric($v) ? (int) round((float) $v) : 0;
        $preco = is_array($o['price'] ?? null) ? $o['price'] : [];
        $endereco = is_array($o['receive_address'] ?? null) ? $o['receive_address'] : [];
        $tipoEntrega = (int) ($o['delivery_type'] ?? self::ENTREGA_DA_LOJA);
        $entrega = $tipoEntrega !== self::RETIRADA && (int) ($o['fulfillment_mode'] ?? 0) !== 1;
        if (!$entrega) {
            $tipoEntrega = self::RETIRADA;
        }

        // ---- Itens ----
        $itens = [];
        foreach (array_filter(is_array($o['order_items'] ?? null) ? $o['order_items'] : [], 'is_array') as $item) {
            $quantidade = max(1, $inteiro($item['amount'] ?? 1));
            $partes = array_filter([
                implode(', ', self::complementos(is_array($item['sub_item_list'] ?? null) ? $item['sub_item_list'] : [])),
                strtolower((string) ($item['sales_type'] ?? '')) === 'weight' && $inteiro($item['weight'] ?? 0) > 0 ? $inteiro($item['weight']) . ' g' : '',
                $texto($item['remark'] ?? '', 200) !== '' ? 'Obs: ' . $texto($item['remark'], 200) : '',
            ]);
            $itens[] = [
                'item_id' => null,
                'tipo' => 'simples',
                'nome' => $texto($item['name'] ?? 'Item', 120) ?: 'Item',
                'quantidade' => $quantidade,
                'preco_unit_centavos' => (int) round($inteiro($item['total_price'] ?? 0) / $quantidade),
                'montagem' => null,
                'observacoes' => mb_substr(implode(' · ', $partes), 0, 500),
            ];
        }
        if ($itens === []) {
            $itens[] = ['item_id' => null, 'tipo' => 'simples', 'nome' => 'Pedido da 99Food (sem itens)', 'quantidade' => 1, 'preco_unit_centavos' => 0, 'montagem' => null, 'observacoes' => ''];
        }
        $somaItens = array_sum(array_map(static fn (array $i): int => $i['preco_unit_centavos'] * $i['quantidade'], $itens));

        // ---- Valores ----
        $subtotal = $inteiro($preco['order_price'] ?? 0) ?: $somaItens;
        // Na entrega da 99Food a taxa de entrega é da 99Food, não da loja.
        $taxa = $tipoEntrega === self::ENTREGA_DA_LOJA ? $inteiro($preco['delivery_price'] ?? 0) : 0;
        $total = $tipoEntrega !== self::ENTREGA_DA_99 && is_numeric($preco['real_pay_price'] ?? null)
            ? $inteiro($preco['real_pay_price'])
            : max(0, $subtotal - $inteiro($preco['items_discount'] ?? 0) + $taxa + $inteiro($preco['meal_top_up_price'] ?? 0) + $inteiro($preco['service_price'] ?? 0));

        // ---- Pagamento ----
        $canal = (int) ($o['pay_channel'] ?? 0);
        $tipoPagamento = (int) ($o['pay_type'] ?? 1);
        $naHora = self::pagaNaHora($o);
        $dinheiro = $canal === 153 || ($tipoPagamento === 2 && $canal !== 154);
        $aCobrar = self::aCobrarCentavos($o);
        $nomeCanal = self::CANAIS[$canal] ?? ($dinheiro ? 'Dinheiro' : 'Cartão');
        $reais = static fn (int $c): string => 'R$ ' . number_format($c / 100, 2, ',', '.');
        if (!$naHora) {
            $pagamentoTexto = "Pago online na 99Food ({$nomeCanal})";
        } elseif ($tipoEntrega === self::ENTREGA_DA_99) {
            $pagamentoTexto = $aCobrar > 0
                ? "{$nomeCanal} com o entregador da 99Food: ele paga {$reais($aCobrar)} à loja na coleta"
                : "{$nomeCanal} com o entregador da 99Food (o valor que ele paga à loja chega quando a 99Food chamar o entregador)";
        } else {
            $pagamentoTexto = ($tipoEntrega === self::RETIRADA ? 'Cobrar na retirada: ' : 'Cobrar na entrega: ') . "{$nomeCanal} {$reais($aCobrar)}";
        }
        // Troco: o cliente diz a nota (change_for, em centavos como o resto; unidade ainda a conferir na 99Food, docs/99FOOD.md seção 7).
        $troco = null;
        if ($dinheiro && $inteiro($o['change_for'] ?? 0) > 0) {
            $troco = $inteiro($o['change_for']);
            $pagamentoTexto .= " · troco para {$reais($troco)}" . ($aCobrar > 0 ? ' (levar ' . $reais(max(0, $troco - $aCobrar)) . ')' : '');
        }

        // ---- Endereço e observações ----
        $lat = $endereco['poi_lat'] ?? null;
        $lng = $endereco['poi_lng'] ?? null;
        $coordenadas = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180 && ((float) $lat != 0.0 || (float) $lng != 0.0);
        $rua = $texto($endereco['street_name'] ?? '', 120) ?: ($texto($endereco['poi_display_name'] ?? '', 120) ?: $texto($endereco['poi_address'] ?? '', 120));
        $observacoes = array_filter([
            $texto($o['remark'] ?? '', 200),
            ($o['need_cutlery'] ?? false) === true ? 'Mandar talheres' : '',
        ]);
        $nome = $texto($endereco['name'] ?? '', 80) ?: $texto(trim(((string) ($endereco['first_name'] ?? '')) . ' ' . ((string) ($endereco['last_name'] ?? ''))), 80);

        $pedido = [
            'cliente_nome' => $nome ?: 'Cliente 99Food',
            // O telefone da 99Food é virtual, com ramal (locator): fica em food99_pedidos, não vira cadastro de cliente.
            'cliente_telefone' => '',
            'tipo' => $entrega ? 'entrega' : 'retirada',
            'mesa' => null,
            'endereco_rua' => $entrega ? ($rua ?: 'Endereço na 99Food') : null,
            'endereco_numero' => $entrega ? ($texto($endereco['street_number'] ?? '', 20) ?: ($texto($endereco['house_number'] ?? '', 20) ?: 's/n')) : null,
            'endereco_bairro' => $entrega ? $texto($endereco['district'] ?? '', 80) : null,
            'endereco_complemento' => $entrega ? $texto($endereco['complement'] ?? '', 80) : null,
            'endereco_referencia' => $entrega ? $texto($endereco['reference'] ?? '', 120) : null,
            'entrega_lat' => $entrega && $coordenadas ? round((float) $lat, 6) : null,
            'entrega_lng' => $entrega && $coordenadas ? round((float) $lng, 6) : null,
            'pagamento' => $dinheiro ? 'dinheiro' : 'cartao',
            'troco_para_centavos' => $troco,
            'observacoes' => mb_substr(implode(' · ', $observacoes), 0, 300),
            'subtotal_centavos' => $subtotal,
            'taxa_entrega_centavos' => $taxa,
            'total_centavos' => $total,
            'origem' => '99food',
        ];
        $codigoColeta = match ($tipoEntrega) {
            self::ENTREGA_DA_99 => $texto($o['handover_code'] ?? '', 20) ?: $texto($o['pickup_code'] ?? '', 20),
            self::RETIRADA => $texto($o['takeaway_code'] ?? '', 20),
            default => '',
        };
        $extra = [
            'numero' => $texto($o['order_index'] ?? '', 20) ?: substr((string) $o['order_id'], -4),
            'shop_id' => $texto($o['shop']['shop_id'] ?? '', 30) ?: null,
            'tipo_entrega' => $tipoEntrega,
            'pago_online' => !$naHora,
            'pagamento_texto' => mb_substr($pagamentoTexto, 0, 200),
            'a_cobrar_centavos' => $aCobrar,
            'telefone' => $texto($endereco['virtual_phone_number'] ?? '', 30),
            'codigo_coleta' => $codigoColeta,
        ];
        return [$pedido, $itens, $extra];
    }

    /** Pagamento na hora (dinheiro ou maquininha), e não online no app. */
    private static function pagaNaHora(array $o): bool
    {
        return (int) ($o['pay_method'] ?? 1) === 2 || in_array((int) ($o['pay_type'] ?? 1), [2, 3], true)
            || in_array((int) ($o['pay_channel'] ?? 0), [153, 154], true);
    }

    /**
     * Quanto a loja recebe na hora (a 99Food manda usar os valores dela, sem recalcular): pagamento na hora com entrega da
     * 99Food = shop_paid_money (o entregador paga à loja); entrega da loja ou retirada = customer_need_paying_money.
     * Pago online = 0.
     */
    public static function aCobrarCentavos(array $o): int
    {
        if (!self::pagaNaHora($o)) {
            return 0;
        }
        $preco = is_array($o['price'] ?? null) ? $o['price'] : [];
        $campo = (int) ($o['delivery_type'] ?? self::ENTREGA_DA_LOJA) === self::ENTREGA_DA_99 ? 'shop_paid_money' : 'customer_need_paying_money';
        return max(0, is_numeric($preco[$campo] ?? null) ? (int) $preco[$campo] : 0);
    }

    /**
     * Complementos (sub_item_list), em qualquer nível: "1x Molho branco (2x Bacon)". A quantidade é por unidade do item.
     * @param array<mixed> $lista
     * @return list<string>
     */
    private static function complementos(array $lista): array
    {
        $linhas = [];
        foreach (array_filter($lista, 'is_array') as $sub) {
            $nome = mb_substr(trim((string) ($sub['name'] ?? '')), 0, 80);
            if ($nome === '') {
                continue;
            }
            $dentro = self::complementos(is_array($sub['sub_item_list'] ?? null) ? $sub['sub_item_list'] : []);
            $linhas[] = max(1, (int) ($sub['amount'] ?? 1)) . 'x ' . $nome . ($dentro !== [] ? ' (' . implode(', ', $dentro) . ')' : '');
        }
        return $linhas;
    }

    /**
     * Promoções (com quanto a loja paga), CPF da nota, taxas extras, ramal do telefone e o order_id, lidos do pedido original.
     * @return array{cupons: list<string>, documento: string, taxas_adicionais_centavos: int, localizador: string}
     */
    public static function detalhesDoPedido(array $o): array
    {
        $reais = static fn (mixed $c): string => 'R$ ' . number_format(((int) (is_numeric($c) ? $c : 0)) / 100, 2, ',', '.');
        $cupons = [];
        foreach (is_array($o['promotions'] ?? null) ? $o['promotions'] : [] as $p) {
            if (is_array($p) && (int) ($p['promo_discount'] ?? 0) > 0) {
                $cupons[] = 'Promoção de ' . $reais($p['promo_discount']) . ' · a loja paga ' . $reais($p['shop_subside_price'] ?? 0);
            }
        }
        $preco = is_array($o['price'] ?? null) ? $o['price'] : [];
        $taxas = is_array($preco['others_fees'] ?? null) ? $preco['others_fees'] : [];
        $extras = 0;
        foreach (['small_order_price', 'service_price', 'meal_top_up_price'] as $campo) {
            $extras += (int) ($taxas[$campo] ?? $preco[$campo] ?? 0);
        }
        $cpf = trim((string) ($o['receive_address']['cpf'] ?? ''));
        return [
            'cupons' => $cupons,
            'documento' => $cpf === '' || $cpf === '0' ? '' : 'CPF ' . $cpf,
            'taxas_adicionais_centavos' => $extras,
            'localizador' => mb_substr(trim((string) ($o['receive_address']['locator'] ?? '')), 0, 20),
        ];
    }

    /** Campos da 99Food de cada pedido de origem "99food" (cartão, detalhe e comanda). @param list<int> $ids */
    public static function dadosDosPedidos(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $pdo = Banco::conexao();
        $marcas = implode(', ', array_fill(0, count($ids), '?'));
        $sql = $pdo->prepare("SELECT f.*, (SELECT COUNT(*) FROM food99_acoes a WHERE a.pedido_id = f.pedido_id AND a.estado = 'falhou') AS falhas
                              FROM food99_pedidos f WHERE f.pedido_id IN ({$marcas})");
        $sql->execute($ids);
        $linhas = $sql->fetchAll();
        // O último aviso de cada pedido (cancelamento parcial, pedido de cancelamento ou de reembolso).
        $alertas = [];
        if ($linhas !== []) {
            $ids99 = array_column($linhas, 'food99_id');
            $tipos = array_keys(self::ALERTAS);
            $ev = $pdo->prepare('SELECT food99_pedido, tipo FROM food99_eventos WHERE tipo IN (' . implode(', ', array_fill(0, count($tipos), '?')) . ')
                                 AND food99_pedido IN (' . implode(', ', array_fill(0, count($ids99), '?')) . ') ORDER BY recebido_em');
            $ev->execute([...$tipos, ...$ids99]);
            foreach ($ev as $e) {
                $alertas[$e['food99_pedido']] = self::ALERTAS[$e['tipo']];
            }
        }
        $dados = [];
        foreach ($linhas as $f) {
            $detalhes = self::detalhesDoPedido(Food99Api::lerJson((string) $f['dados']) ?? []);
            $status = (int) $f['status_food99'];
            $dados[(int) $f['pedido_id']] = [
                'display_id' => $f['numero'],
                'id_completo' => (string) $f['food99_id'],
                'status' => $status,
                'rotulo' => $status >= self::CANCELADO ? 'Cancelado' : (self::ROTULOS_STATUS[$status] ?? (string) $status),
                'pago_online' => (int) $f['pago_online'] === 1,
                'pagamento_texto' => $f['pagamento_texto'],
                'a_cobrar_centavos' => (int) $f['a_cobrar_centavos'],
                'telefone' => $f['telefone'],
                'localizador' => $detalhes['localizador'],
                'codigo_coleta' => $f['codigo_coleta'],
                'entrega_da_plataforma' => (int) $f['tipo_entrega'] === self::ENTREGA_DA_99,
                // Entrega da 99Food paga em dinheiro: o cliente paga ao entregador da 99Food, e ele paga a loja na coleta.
                'pago_pelo_entregador' => (int) $f['tipo_entrega'] === self::ENTREGA_DA_99 && (int) $f['pago_online'] !== 1,
                'agendado_para' => null,
                'confirmado' => $f['confirmado_em'] !== null,
                'prazo_confirmacao_min' => self::PRAZO_CONFIRMACAO_MIN,
                'simulado' => (int) $f['simulado'] === 1,
                'falhas' => (int) $f['falhas'],
                'cupons' => $detalhes['cupons'],
                'documento' => $detalhes['documento'],
                'taxas_adicionais_centavos' => $detalhes['taxas_adicionais_centavos'],
                'alerta' => $alertas[$f['food99_id']] ?? null,
            ];
        }
        return $dados;
    }

    // =====================================================================================================================
    // Kanban → 99Food
    // =====================================================================================================================

    /**
     * O pedido mudou de etapa no painel: enfileira o que a 99Food precisa saber e já tenta enviar. Nunca derruba o Kanban.
     * Em preparo não tem chamada na 99Food (só garante a confirmação). Saiu e entregue só existem na entrega da loja.
     * $codigoCancelamento: um reason_id da lista fixa da 99Food; sem ele, "Outro motivo" com o texto que a pessoa escreveu.
     */
    public function statusMudou(array $pedido, string $para, ?string $motivo, ?string $codigoCancelamento = null): void
    {
        if (($pedido['origem'] ?? '') !== '99food') {
            return;
        }
        try {
            $f = $this->doPedido((int) $pedido['id']);
            if ($f === null || (int) $f['status_food99'] >= self::CANCELADO) {
                return;   // cancelado na 99Food: nada mais vai para lá
            }
            $daLoja = (int) $f['tipo_entrega'] === self::ENTREGA_DA_LOJA;
            $acoes = match ($para) {
                'em_preparo' => ['confirmar'],
                'pronto', 'aguardando_retirada' => ['confirmar', 'pronto'],
                'saiu_entrega' => $daLoja ? ['confirmar', 'pronto', 'saiu'] : ['confirmar', 'pronto'],
                // Retirada: "concluído" no quadro é o cliente que retirou (Confirm Order Pickup). Entrega da 99Food: quem conclui é ela.
                'concluido' => $daLoja ? ['confirmar', 'pronto', 'saiu', 'entregue']
                    : ((int) $f['tipo_entrega'] === self::RETIRADA ? ['confirmar', 'pronto', 'retirado'] : []),
                'cancelado' => ['cancelar'],
                default => [],
            };
            foreach ($acoes as $acao) {
                $corpo = null;
                if ($acao === 'cancelar') {
                    $codigo = (int) $codigoCancelamento;
                    $corpo = isset(Food99Api::MOTIVOS_CANCELAMENTO[$codigo])
                        ? ['reason_id' => $codigo, 'reason' => (string) $motivo]
                        : ['reason_id' => Food99Api::MOTIVO_OUTRO, 'reason' => (string) ($motivo ?: 'Cancelado pela loja')];
                }
                $this->enfileirar((int) $pedido['id'], $acao, $corpo);
            }
            $this->processarAcoes(5);
        } catch (\Throwable $e) {
            error_log('[99food] etapa do pedido ' . $pedido['id'] . ': ' . $e->getMessage());
        }
    }

    /** Enfileira uma ação (uma vez só por pedido; o cancelamento substitui o que ainda não saiu). */
    private function enfileirar(int $pedidoId, string $acao, ?array $corpo = null): void
    {
        $pdo = Banco::conexao();
        $ja = $pdo->prepare("SELECT COUNT(*) FROM food99_acoes WHERE pedido_id = ? AND acao = ? AND estado IN ('pendente', 'feita')");
        $ja->execute([$pedidoId, $acao]);
        if ((int) $ja->fetchColumn() > 0) {
            return;
        }
        $agora = Relogio::agora();
        if ($acao === 'cancelar') {
            $pdo->prepare("UPDATE food99_acoes SET estado = 'falhou', erro = 'Pedido cancelado antes do envio' WHERE pedido_id = ? AND estado = 'pendente'")->execute([$pedidoId]);
        }
        Banco::inserir($pdo, 'INSERT INTO food99_acoes (pedido_id, acao, corpo, estado, tentativas, proxima_em, criado_em) VALUES (?, ?, ?, ?, 0, ?, ?)',
            [$pedidoId, $acao, $corpo === null ? null : json_encode($corpo, JSON_UNESCAPED_UNICODE), 'pendente', $agora, $agora]);
    }

    /**
     * Envia as ações na ordem em que foram pedidas. Ação de um pedido que falhou agora segura as seguintes do mesmo pedido
     * (a ordem importa). Pedido simulado: a ação vale sem chamar a 99Food. @return int quantas saíram
     */
    public function processarAcoes(int $limite): int
    {
        $pdo = Banco::conexao();
        $sql = $pdo->prepare("SELECT a.*, f.food99_id, f.simulado, f.dados FROM food99_acoes a JOIN food99_pedidos f ON f.pedido_id = a.pedido_id
                              WHERE a.estado = 'pendente' AND a.proxima_em <= ? ORDER BY a.id LIMIT " . max(1, $limite));
        $sql->execute([Relogio::agora()]);
        $feitas = 0;
        $token = null;
        $bloqueados = [];
        foreach ($sql->fetchAll() as $acao) {
            $pedidoId = (int) $acao['pedido_id'];
            if (isset($bloqueados[$pedidoId])) {
                continue;
            }
            $trava = $pdo->prepare("UPDATE food99_acoes SET tentativas = tentativas + 1, proxima_em = ? WHERE id = ? AND estado = 'pendente' AND tentativas = ?");
            $trava->execute([gmdate('Y-m-d H:i:s', time() + 60), $acao['id'], $acao['tentativas']]);
            if ($trava->rowCount() !== 1) {
                continue;
            }
            if ((int) $acao['simulado'] === 1) {
                $r = ['ok' => true, 'errno' => 0, 'erro' => null, 'request_id' => ''];
            } else {
                $token ??= $this->token();
                $r = $token === null
                    ? ['ok' => false, 'errno' => null, 'erro' => 'A 99Food não está conectada (sem token da loja).', 'request_id' => '']
                    : $this->enviarAcao($token, $acao);
                if ($r['errno'] === Food99Api::ERRNO_TOKEN_VENCIDO) {
                    $this->tokenRecusado();
                    $token = null;
                }
            }
            $tentativas = (int) $acao['tentativas'] + 1;
            if ($r['ok']) {
                $pdo->prepare("UPDATE food99_acoes SET estado = 'feita', feita_em = ?, erro = NULL WHERE id = ?")->execute([Relogio::agora(), $acao['id']]);
                if ($acao['acao'] === 'confirmar') {
                    $f = $this->doPedido($pedidoId);
                    $this->atualizar($pedidoId, ['confirmado_em' => $f['confirmado_em'] ?? Relogio::agora()]
                        + ((int) ($f['status_food99'] ?? 0) < 200 ? ['status_food99' => 200] : []));
                    $this->tocarPedido($pedidoId);
                }
                $feitas++;
                continue;
            }
            $bloqueados[$pedidoId] = true;
            // Dado recusado (10002) não melhora tentando de novo.
            $desiste = $tentativas >= self::TENTATIVAS || $r['errno'] === 10002;
            $erro = (string) $r['erro'] . ($r['request_id'] !== '' ? " (requestId {$r['request_id']})" : '');
            $pdo->prepare('UPDATE food99_acoes SET estado = ?, erro = ?, proxima_em = ? WHERE id = ?')->execute([
                $desiste ? 'falhou' : 'pendente', mb_substr($erro, 0, 300), gmdate('Y-m-d H:i:s', time() + 30 * $tentativas), $acao['id'],
            ]);
            $this->registrarErro("Pedido #{$pedidoId}, ação {$acao['acao']}: {$erro}" . ($desiste ? ' (desistiu; faça no app da 99Food)' : ''));
            $this->tocarPedido($pedidoId);
        }
        return $feitas;
    }

    /** @param array<string,mixed> $acao linha de food99_acoes com food99_id e dados */
    private function enviarAcao(string $token, array $acao): array
    {
        $id = (string) $acao['food99_id'];
        $corpo = $acao['corpo'] === null ? [] : (json_decode((string) $acao['corpo'], true) ?: []);
        return match ($acao['acao']) {
            'confirmar' => $this->api->confirmar($token, $id),
            'pronto' => $this->api->pronto($token, $id),
            'entregue' => $this->api->entregue($token, $id),
            'retirado' => $this->api->retirado($token, $id),
            'cancelar' => $this->api->cancelar($token, $id, (int) ($corpo['reason_id'] ?? Food99Api::MOTIVO_OUTRO), (string) ($corpo['reason'] ?? '')),
            'saiu' => $this->saiu($token, (int) $acao['pedido_id'], $id, Food99Api::lerJson((string) $acao['dados']) ?? []),
            default => ['ok' => false, 'errno' => null, 'erro' => 'Ação desconhecida: ' . $acao['acao'], 'request_id' => ''],
        };
    }

    /**
     * Saiu para entrega (entrega da loja): a 99Food exige nome e telefone do entregador. O nome vem de quem está com o pedido
     * (módulo de entregas); o telefone é o WhatsApp da loja (o cadastro de pessoas não tem telefone). A entrega prevista é a
     * da 99Food, ou daqui a 30 minutos.
     */
    private function saiu(string $token, int $pedidoId, string $food99Id, array $original): array
    {
        $sql = Banco::conexao()->prepare('SELECT u.nome FROM pedidos p JOIN usuarios u ON u.id = p.entregador_id WHERE p.id = ?');
        $sql->execute([$pedidoId]);
        $nome = (string) ($sql->fetchColumn() ?: 'Entregador da loja');
        $telefone = preg_replace('/\D/', '', $this->config->get('whatsapp_loja')) ?? '';
        if (strlen($telefone) > 11 && str_starts_with($telefone, '55')) {
            $telefone = substr($telefone, 2);
        }
        $previsto = (int) ($original['expected_arrived_eta'] ?? 0);
        return $this->api->saiuParaEntrega($token, $food99Id, ['nome' => $nome, 'telefone' => $telefone], time(), $previsto > time() ? $previsto : time() + 1800);
    }

    // =====================================================================================================================
    // Simulador
    // =====================================================================================================================

    /**
     * Pedido de teste no formato da 99Food, com um item do cardápio atual, pelo mesmo caminho de um real (importar →
     * confirmar). As ações dele não chamam a 99Food.
     * @param int $tipoEntrega RETIRADA, ENTREGA_DA_99 ou ENTREGA_DA_LOJA
     * @return array{id:int, codigo:string, novo:bool}
     */
    public function simularPedido(int $tipoEntrega = self::ENTREGA_DA_LOJA, bool $dinheiro = false): array
    {
        $catalogo = (new \App\Repositories\CardapioRepository())->publico();
        $disponiveis = array_values(array_filter($catalogo['itens'], static fn (array $i): bool => $i['estado'] === 'disponivel'));
        $prato = $disponiveis[0] ?? ['nome' => 'Prato de teste', 'preco_centavos' => 3490];
        $precoPrato = (int) ($prato['preco_centavos'] ?? $prato['preco_base_centavos'] ?? 0) ?: 2990;
        $subtotal = $precoPrato + 400;
        $taxa = $tipoEntrega === self::ENTREGA_DA_LOJA ? 799 : 0;
        $pago = $subtotal - 500 + $taxa;
        $id = (string) random_int(5_764_000_000_000_000_000, 5_764_999_999_999_999_999);
        $pedido = [
            'order_id' => $id, 'status' => 100, 'order_index' => random_int(1, 99), 'remark' => '', 'country' => 'BR', 'timezone' => 'America/Sao_Paulo',
            'pay_type' => $dinheiro ? 2 : 1, 'pay_method' => $dinheiro ? 2 : 1, 'pay_channel' => $dinheiro ? 153 : 150, 'change_for' => $dinheiro ? 10000 : 0,
            'delivery_type' => $tipoEntrega, 'fulfillment_mode' => $tipoEntrega === self::RETIRADA ? 1 : 0,
            'create_time' => time(), 'expected_arrived_eta' => time() + 2700, 'need_cutlery' => true,
            'handover_code' => $tipoEntrega === self::ENTREGA_DA_99 ? (string) random_int(1000, 9999) : '',
            'takeaway_code' => $tipoEntrega === self::RETIRADA ? (string) random_int(1000, 9999) : '',
            'price' => [
                'order_price' => $subtotal, 'items_discount' => 500, 'delivery_price' => $taxa, 'delivery_discount' => 0, 'real_pay_price' => $pago,
                'real_price' => $pago + 250, 'refund_price' => 0, 'customer_need_paying_money' => $dinheiro ? $pago : 0,
                'shop_paid_money' => $dinheiro ? $subtotal - 500 : 0,
                'others_fees' => ['small_order_price' => 0, 'total_tip_money' => 0, 'service_price' => 0, 'coupon_discount' => 0],
            ],
            'shop' => ['shop_id' => '5764607688097661019', 'app_shop_id' => $this->appShopId(), 'shop_name' => $this->config->get('nome_loja', 'Loja')],
            'receive_address' => [
                'name' => 'Cliente 99Food (teste)', 'first_name' => 'Cliente', 'last_name' => '99Food', 'calling_code' => '+55', 'cpf' => '12345678909',
                'virtual_phone_number' => '0800 000 0099', 'locator' => (string) random_int(10_000_000, 99_999_999),
                'street_name' => 'Rua das Laranjeiras', 'street_number' => '250', 'district' => 'Centro', 'complement' => 'Apto 31',
                'reference' => 'Perto da padaria', 'city' => 'São Paulo', 'poi_lat' => -23.5505, 'poi_lng' => -46.6333,
            ],
            'order_items' => [[
                'app_item_id' => (string) ($prato['id'] ?? ''), 'name' => $prato['nome'], 'amount' => 1, 'sku_price' => $precoPrato, 'total_price' => $subtotal,
                'real_price' => $subtotal - 500, 'remark' => 'Sem cebola, por favor', 'sales_type' => 'Unit',
                'sub_item_list' => [['name' => 'Bacon extra', 'amount' => 1, 'sku_price' => 400, 'total_price' => 400, 'sub_item_list' => []]],
                'promotion_detail' => ['promo_type' => 2, 'promo_discount' => 500, 'shop_subside_price' => 250],
            ]],
            'promotions' => [['promo_type' => 2, 'promo_discount' => 500, 'shop_subside_price' => 250]],
        ];
        $resultado = $this->importar($pedido, true);
        Banco::conexao()->prepare('INSERT INTO food99_eventos (id, tipo, food99_pedido, recebido_em, processado_em, resultado) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['simulado-' . bin2hex(random_bytes(8)), 'orderNew', $id, Relogio::agora(), Relogio::agora(), 'pedido_criado']);
        return $resultado;
    }

    // =====================================================================================================================
    // Painel: credenciais, conexão, loja e situação (Etapa 5, D171)
    // =====================================================================================================================

    /** Tempos de pausa que a 99Food aceita (pause_time) e os motivos (pause_reason_code). */
    public const PAUSAS = [1 => '10 minutos', 2 => '20 minutos', 3 => '30 minutos', 4 => 'Até o fim do dia'];
    public const MOTIVOS_PAUSA = [
        1002 => 'Falta de pessoal no momento', 1003 => 'Falta de ingrediente', 1005 => 'Muitos pedidos no salão',
        1001 => 'Equipamento quebrado ou falta de luz, água ou gás', 1004 => 'Perto da hora de fechar', 1006 => 'Outro motivo',
    ];

    /**
     * Grava o App ID e o App Secret digitados na tela 99Food (como no D82): o secret é cifrado e nunca volta para o navegador;
     * em branco, mantém o salvo. Trocar as credenciais esquece o token da loja (ele é do aplicativo antigo).
     * @return array<string,mixed> a situação atualizada
     */
    public function salvarCredenciais(string $appId, string $secret): array
    {
        $atual = Food99Api::credenciais();
        if ($atual['origem'] === 'ambiente') {
            throw new \App\Core\ErroHttp(409, 'food99_credenciais_no_ambiente', 'As credenciais vêm das variáveis de ambiente do servidor (FOOD99_APP_ID e FOOD99_APP_SECRET). Para trocar por aqui, apague essas variáveis no servidor.');
        }
        if (!\App\Core\Segredo::disponivel()) {
            throw new \App\Core\ErroHttp(409, 'food99_sem_app_key', 'O servidor está sem APP_KEY, que protege o App Secret. Defina APP_KEY nas variáveis de ambiente.');
        }
        $appId = trim($appId);
        $secret = trim($secret);
        $erros = [];
        if (!Food99Api::idValido($appId)) {
            $erros['app_id'] = 'Cole o App ID do aplicativo (só números, como aparece no portal da 99Food).';
        }
        if ($secret === '' && $atual['secret'] === '') {
            $erros['app_secret'] = 'Cole o App Secret do aplicativo.';
        } elseif ($secret !== '' && preg_match('/^\S{8,200}$/', $secret) !== 1) {
            $erros['app_secret'] = 'O App Secret não pode ter espaços nem quebras de linha (8 a 200 caracteres).';
        }
        if ($erros !== []) {
            throw \App\Core\ErroHttp::validacao($erros);
        }
        $valores = ['food99_app_id' => $appId];
        if ($secret !== '') {
            $valores['food99_app_secret'] = \App\Core\Segredo::cifrar($secret);
        }
        $mudou = $appId !== $atual['id'] || $secret !== '';
        $this->config->salvar($valores);
        if ($appId !== $atual['id']) {
            $this->soltarLoja();   // outro aplicativo: a loja ligada era do antigo
        } elseif ($mudou) {
            $this->esquecerToken();
        }
        return $this->situacao();
    }

    /** Apaga as credenciais guardadas pela tela (as do ambiente não são tocadas) e esquece o token. */
    public function removerCredenciais(): array
    {
        if (Food99Api::credenciais()['origem'] === 'ambiente') {
            throw new \App\Core\ErroHttp(409, 'food99_credenciais_no_ambiente', 'As credenciais vêm das variáveis de ambiente do servidor: só dá para tirá-las lá.');
        }
        $this->config->salvar(['food99_app_id' => '', 'food99_app_secret' => '']);
        $this->soltarLoja();
        return $this->situacao();
    }

    /** Esquece a loja ligada (e o token e o link dela) só deste lado. */
    private function soltarLoja(): void
    {
        $this->gravarConexao(['app_shop_id' => null, 'estado' => 'desconectado', 'auth_token' => null, 'token_expira_em' => null, 'status_loja' => null]);
        $this->config->salvar(['food99_link' => '', 'food99_link_em' => '0', 'food99_token_espera_ate' => '0']);
    }

    /**
     * O link de autorização para o superadministrador da loja na 99Food abrir (vale 7 dias). Guardado para a tela mostrar o
     * mesmo link; $novo pede outro.
     * @return array<string,mixed> a situação atualizada
     */
    public function gerarLink(bool $novo = false): array
    {
        if (!Food99Api::configurada()) {
            throw new \App\Core\ErroHttp(409, 'food99_sem_credenciais', 'Preencha o App ID e o App Secret antes de ligar a loja.');
        }
        if (!$novo && $this->linkGuardado() !== null) {
            return $this->situacao();
        }
        $r = $this->api->linkDeAutorizacao();
        $url = is_array($r['dados']) ? (string) ($r['dados']['url'] ?? '') : '';
        if (!$r['ok'] || !str_starts_with($url, 'https://') || strlen($url) > 2000) {
            $erro = $r['ok'] ? 'A 99Food não devolveu o link de autorização.' : (string) $r['erro'];
            $this->registrarErro('Link de autorização: ' . $erro . ($r['request_id'] !== '' ? " (requestId {$r['request_id']})" : ''));
            throw new \App\Core\ErroHttp(502, 'food99_link', $erro . ($r['request_id'] !== '' ? " (requestId {$r['request_id']})" : ''));
        }
        $this->config->salvar(['food99_link' => $url, 'food99_link_em' => (string) time()]);
        return $this->situacao();
    }

    /** @return array{url:string, expira_em:string}|null */
    private function linkGuardado(): ?array
    {
        $url = (string) $this->config->get('food99_link', '');
        $em = (int) $this->config->get('food99_link_em', '0');
        if ($url === '' || time() - $em > self::LINK_VALE_S) {
            return null;
        }
        return ['url' => $url, 'expira_em' => gmdate('Y-m-d\TH:i:s\Z', $em + 7 * 86400)];
    }

    /**
     * Desliga a loja do aplicativo na 99Food (Unbind Store) e esquece a loja aqui. Sem token (loja já desligada lá, ou a
     * 99Food recusou o aplicativo), só esquece aqui.
     * @return array<string,mixed> a situação atualizada
     */
    public function desligarLoja(): array
    {
        if ($this->appShopId() === '') {
            return $this->situacao();
        }
        $token = $this->token();
        if ($token !== null) {
            $r = $this->api->desligarLoja($token);
            if (!$r['ok'] && $r['errno'] !== Food99Api::ERRNO_TOKEN_VENCIDO) {
                throw new \App\Core\ErroHttp($r['limitado'] ? 429 : 502, 'food99_desligar', (string) $r['erro'] . ($r['request_id'] !== '' ? " (requestId {$r['request_id']})" : ''));
            }
        }
        $this->soltarLoja();
        return $this->situacao();
    }

    private function esquecerToken(): void
    {
        $this->gravarConexao(['estado' => 'desconectado', 'auth_token' => null, 'token_expira_em' => null, 'ultimo_erro' => null, 'ultimo_erro_em' => null]);
        $this->config->salvar(['food99_token_espera_ate' => '0']);
    }

    /**
     * "Conectar": pede o token da loja agora (é o que prova que o App ID, o App Secret e a loja ligada ao aplicativo valem).
     * @return array{ok:bool, situacao:array<string,mixed>}
     */
    public function conectar(): array
    {
        if (!Food99Api::configurada()) {
            throw new \App\Core\ErroHttp(409, 'food99_sem_credenciais', 'Preencha o App ID e o App Secret antes de conectar.');
        }
        if ($this->appShopId() === '') {
            throw new \App\Core\ErroHttp(409, 'food99_sem_loja', 'Nenhuma loja ligada ainda: gere o link de autorização e abra com o login da loja na 99Food.');
        }
        $this->config->salvar(['food99_token_espera_ate' => '0']);
        return ['ok' => $this->token() !== null, 'situacao' => $this->situacao()];
    }

    /**
     * Abre, pausa ou fecha a loja na 99Food (Set Store Status, no máximo 1 por minuto). A 99Food só aceita o pedido: o estado de
     * verdade chega depois, no webhook shopStatus. Fechar (Business Close) vale também para o dia seguinte, até alguém abrir; uma
     * loja fechada não pode ser pausada (abra antes). Loja fechada à mão no app da 99Food só abre pelo app.
     * @return array<string,mixed> a situação atualizada
     */
    public function mudarLoja(string $acao, int $pausa = 0, int $motivo = 0): array
    {
        $campos = match ($acao) {
            'abrir' => ['store_status' => 1],
            'fechar' => ['store_status' => 2],
            // auto_switch 2: a loja volta sozinha quando a pausa acaba (sem ele, alguém tem de abrir).
            'pausar' => ['store_status' => 3, 'auto_switch' => 2, 'pause_time' => $pausa, 'pause_reason_code' => $motivo],
            default => throw \App\Core\ErroHttp::validacao(['acao' => 'Escolha abrir, pausar ou fechar.']),
        };
        if ($acao === 'pausar') {
            $erros = [];
            if (!isset(self::PAUSAS[$pausa])) {
                $erros['pausa'] = 'Escolha por quanto tempo a loja fica pausada.';
            }
            if (!isset(self::MOTIVOS_PAUSA[$motivo])) {
                $erros['motivo_pausa'] = 'Escolha o motivo da pausa.';
            }
            if ($erros !== []) {
                throw \App\Core\ErroHttp::validacao($erros);
            }
        }
        $token = $this->token();
        if ($token === null) {
            throw new \App\Core\ErroHttp(409, 'food99_desconectada', 'A 99Food não está conectada. Confira as credenciais e clique em Conectar.');
        }
        $r = $this->api->statusDaLoja($token, $campos);
        if (!$r['ok']) {
            if ($r['errno'] === Food99Api::ERRNO_TOKEN_VENCIDO) {
                $this->tokenRecusado();
            }
            throw new \App\Core\ErroHttp($r['limitado'] ? 429 : 502, 'food99_loja', (string) $r['erro'] . ($r['request_id'] !== '' ? " (requestId {$r['request_id']})" : ''));
        }
        $this->gravarConexao(['status_loja' => ['abrir' => 'abrindo', 'fechar' => 'fechando', 'pausar' => 'pausando'][$acao]]);
        return $this->situacao();
    }

    public function salvarAjustes(bool $confirmarAuto): array
    {
        $this->config->salvar(['food99_confirmar_auto' => $confirmarAuto ? '1' : '0']);
        return $this->situacao();
    }

    /**
     * Motivos de cancelamento que a 99Food aceita para este pedido (lista fixa; "Sem entregador", "Fora da área" e "Área de
     * risco" só na entrega da loja).
     * @return array{origem:string, motivos:list<array{codigo:string, descricao:string}>}
     */
    public function motivosDeCancelamento(int $pedidoId): array
    {
        $f = $this->doPedido($pedidoId);
        if ($f === null) {
            return ['origem' => 'nenhum', 'motivos' => []];
        }
        $daLoja = (int) $f['tipo_entrega'] === self::ENTREGA_DA_LOJA;
        $motivos = [];
        foreach (Food99Api::MOTIVOS_CANCELAMENTO as $codigo => $descricao) {
            if ($daLoja || !in_array($codigo, Food99Api::MOTIVOS_SO_ENTREGA_DA_LOJA, true)) {
                $motivos[] = ['codigo' => (string) $codigo, 'descricao' => $descricao];
            }
        }
        return ['origem' => '99food', 'motivos' => $motivos];
    }

    /** O que o painel mostra (nenhum token, nenhuma credencial). */
    public function situacao(): array
    {
        $c = $this->conexao();
        $pdo = Banco::conexao();
        $cred = Food99Api::credenciais();
        $ultimos = $pdo->query('SELECT f.pedido_id, f.numero, f.status_food99, f.simulado, f.pago_online, f.tipo_entrega, f.criado_em, p.status, p.cliente_nome, p.total_centavos
                                FROM food99_pedidos f JOIN pedidos p ON p.id = f.pedido_id ORDER BY f.pedido_id DESC LIMIT 10')->fetchAll();
        $falhas = $pdo->query("SELECT pedido_id, acao, erro, criado_em FROM food99_acoes WHERE estado = 'falhou' ORDER BY id DESC LIMIT 5")->fetchAll();
        $tokenValido = ($c['auth_token'] ?? '') !== '' && ($c['token_expira_em'] ?? '') > Relogio::agora();
        return [
            'configurado' => Food99Api::configurada(),
            'modo' => Food99Api::configurada() ? 'real' : 'simulado',
            'credenciais' => [
                'origem' => $cred['origem'],
                'app_id' => $cred['id'],
                'secret_salvo' => $cred['secret'] !== '' || $cred['secret_ilegivel'],
                'secret_ilegivel' => $cred['secret_ilegivel'],
                'editavel' => $cred['origem'] !== 'ambiente',
                'app_key_ok' => \App\Core\Segredo::disponivel(),
            ],
            'estado' => !Food99Api::configurada() ? 'desconectado' : ($this->appShopId() === '' ? 'sem_loja'
                : ($tokenValido ? 'conectado' : ($c['estado'] === 'erro' ? 'erro' : 'desconectado'))),
            'app_shop_id' => $this->appShopId(),
            'link' => $this->linkGuardado(),
            'token_expira_em' => $tokenValido ? Relogio::iso($c['token_expira_em']) : null,
            'status_loja' => $c['status_loja'] ?? null,
            'webhook' => ['url' => \App\Integrations\WhatsApp\WhatsApp::urlDoSite() . '/webhook/99food', 'ultimo_em' => Relogio::iso($c['ultimo_webhook_em'] ?? null)],
            'ultimo_erro' => $c['ultimo_erro'] ? ['mensagem' => $c['ultimo_erro'], 'em' => Relogio::iso($c['ultimo_erro_em'])] : null,
            'confirmar_auto' => $this->config->get('food99_confirmar_auto', '1') === '1',
            'prazo_confirmacao_min' => self::PRAZO_CONFIRMACAO_MIN,
            'pausas' => self::PAUSAS,
            'motivos_pausa' => self::MOTIVOS_PAUSA,
            'eventos_pendentes' => (int) $pdo->query('SELECT COUNT(*) FROM food99_eventos WHERE processado_em IS NULL')->fetchColumn(),
            'acoes_pendentes' => (int) $pdo->query("SELECT COUNT(*) FROM food99_acoes WHERE estado = 'pendente'")->fetchColumn(),
            'acoes_com_falha' => array_map(static fn (array $f): array => ['pedido_id' => (int) $f['pedido_id'], 'acao' => $f['acao'], 'erro' => $f['erro'], 'em' => Relogio::iso($f['criado_em'])], $falhas),
            'ultimos' => array_map(static fn (array $u): array => [
                'pedido_id' => (int) $u['pedido_id'], 'numero' => $u['numero'], 'simulado' => (int) $u['simulado'] === 1,
                'rotulo_99food' => (int) $u['status_food99'] >= self::CANCELADO ? 'Cancelado' : (self::ROTULOS_STATUS[(int) $u['status_food99']] ?? (string) $u['status_food99']),
                'pago_online' => (int) $u['pago_online'] === 1, 'tipo_entrega' => (int) $u['tipo_entrega'], 'status' => $u['status'],
                'cliente_nome' => $u['cliente_nome'], 'total_centavos' => (int) $u['total_centavos'], 'criado_em' => Relogio::iso($u['criado_em']),
            ], $ultimos),
        ];
    }
}
