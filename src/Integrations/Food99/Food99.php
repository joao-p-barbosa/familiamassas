<?php
declare(strict_types=1);

namespace App\Integrations\Food99;

use App\Core\Banco;
use App\Core\Relogio;
use App\Repositories\ConfigRepository;

/**
 * Integração com a 99Food (docs/99FOOD.md). O pedido feito no app da 99Food chega por webhook e vai entrar no mesmo Kanban
 * dos outros (origem "99food"), como o do iFood.
 *
 * Etapa 3 (D169), o que existe por enquanto:
 *   1. Webhook: confere a assinatura, grava o evento uma vez só (o id é o hash do corpo, D166) e responde errno 0 na hora.
 *      Nada pesado roda dentro da resposta (a 99Food espera no máximo 6 s e reenvia o que não recebe errno 0).
 *   2. Token da loja: guardado com a validade, renovado sozinho quando vence, respeitando os limites da 99Food.
 * O processamento dos eventos (pedido no Kanban, confirmação, etapas de volta) é a Etapa 4.
 */
final class Food99
{
    /** Identificador da loja no NOSSO sistema (app_shop_id), usado ao ligar a loja ao aplicativo. O piloto tem uma loja só. */
    public const APP_SHOP_ID_PADRAO = 'familiamassas-1';

    /** Renovação do token que falhou: espera 2 minutos (a renovação da 99Food tem 2 minutos de "esfriamento"). */
    private const ESPERA_APOS_FALHA_S = 120;

    public function __construct(
        private readonly Food99Api $api = new Food99Api(),
        private readonly ConfigRepository $config = new ConfigRepository(),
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

    public function appShopId(): string
    {
        return (string) ($this->conexao()['app_shop_id'] ?? '') ?: self::APP_SHOP_ID_PADRAO;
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
        if (!Food99Api::configurada()) {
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
}
