<?php
declare(strict_types=1);

namespace App\Integrations\Food99;

use App\Core\Config;
use App\Core\Segredo;
use App\Repositories\ConfigRepository;

/**
 * Cliente do Protocolo 99Food (https://developer-food.99app.com/pt-BR/openapi), D169. Plano e fatos da API: docs/99FOOD.md.
 *   * Token por loja: GET /v1/auth/authtoken/get com app_id, app_secret e app_shop_id; vencido (errno 10102), GET
 *     /v1/auth/authtoken/refresh e, depois, o get de novo. As duas chamadas: no máximo 1 a cada 30 s.
 *   * Pedido: POST /v1/order/order/{confirm|ready|delivered|cancel} e /v1/order/selfdelivery/dispatch, com JSON
 *     {auth_token, order_id, ...}. O order_id é um número de 64 bits: sai no JSON como número, a partir do texto guardado.
 *   * Loja: POST /v1/shop/shop/setStatus (no máximo 1 por minuto).
 *   * A resposta sempre traz errno (0 = deu certo), errmsg e requestId; o requestId é guardado para abrir chamado na 99Food.
 *   * Webhook: o cabeçalho didi-header-sign é md5(corpo cru . app_secret).
 * Todos os caminhos estão em CAMINHOS: se a 99Food mudar algum na homologação, muda só aqui.
 * O app_id e o app_secret vêm de FOOD99_APP_ID e FOOD99_APP_SECRET (se existirem, valem primeiro) ou dos campos da tela 99Food
 * (secret cifrado por App\Core\Segredo, como no D82). Nunca entram em log nem em mensagem de erro. O transporte HTTP é um
 * parâmetro para os testes não precisarem de rede.
 */
final class Food99Api
{
    public const URL = 'https://openapi.99food.com';

    public const CAMINHOS = [
        'token' => '/v1/auth/authtoken/get',
        'renovar_token' => '/v1/auth/authtoken/refresh',
        'confirmar' => '/v1/order/order/confirm',
        'pronto' => '/v1/order/order/ready',
        'saiu' => '/v1/order/selfdelivery/dispatch',
        'entregue' => '/v1/order/order/delivered',
        'cancelar' => '/v1/order/order/cancel',
        'retirado' => '/v1/order/order/finish',
        'detalhe' => '/v1/order/order/detail',
        'status_loja' => '/v1/shop/shop/setStatus',
        'link_autorizacao' => '/v1/auth/authorizationpage/getUrl',
        'desligar' => '/v1/shop/shop/unbind',
    ];

    /** Limites da 99Food que valem para todos os processos (segundos entre duas chamadas): a hora da última fica no banco. */
    public const ESPERA_S = ['token' => 30, 'renovar_token' => 30, 'status_loja' => 60, 'desligar' => 60];

    /** Limite de 5 por segundo das ações do pedido: espaço mínimo entre duas chamadas seguidas no mesmo processo. */
    private const ESPACO_MS = 200;

    /** Motivos de cancelamento da 99Food (lista fixa). "Só entrega da loja": 1060, 1071 e 1072. */
    public const MOTIVOS_CANCELAMENTO = [
        1010 => 'Item esgotado',
        1020 => 'Loja fechada hoje',
        1030 => 'Loja cheia demais para preparar o pedido',
        1040 => 'Acidente grave ou falta de luz, água ou gás',
        1050 => 'Problema com o cliente',
        1060 => 'Sem entregador disponível',
        1070 => 'Cardápio precisa ser atualizado',
        1071 => 'Endereço fora da área de entrega',
        1072 => 'Endereço em área de risco',
        1073 => 'Suspeita de fraude ou trote',
        1074 => 'Dúvida sobre taxas ou promoções',
        1080 => 'Outro motivo',
    ];
    public const MOTIVOS_SO_ENTREGA_DA_LOJA = [1060, 1071, 1072];
    /** "Outro motivo" sem descrição: a 99Food pede para nunca mandar assim. */
    public const MOTIVO_OUTRO = 1080;

    /** errno que dizem que o token da loja não vale mais. */
    public const ERRNO_TOKEN_VENCIDO = 10102;

    /** @var (callable(string, string, list<string>, ?string): array{status:int, corpo:string, erro:?string})|null */
    private $transporte;

    /** Transporte de quem não passou um: só os testes trocam, para nada sair para a internet. */
    private static $transportePadrao = null;

    /** @var array<string, float> última ação do pedido neste processo (microtime) */
    private static array $ultimaAcao = [];

    public static function trocarTransportePadrao(?callable $transporte): void
    {
        self::$transportePadrao = $transporte;
    }

    /** @param (callable(string, string, list<string>, ?string): array{status:int, corpo:string, erro:?string})|null $transporte */
    public function __construct(?callable $transporte = null)
    {
        $this->transporte = $transporte;
    }

    /**
     * Credenciais do aplicativo: ambiente primeiro (os dois valores), depois os campos da tela 99Food.
     * @return array{id:string, secret:string, origem:string, secret_ilegivel:bool} origem: ambiente | painel | nenhuma
     */
    public static function credenciais(): array
    {
        $id = Config::get('servicos.food99.app_id');
        $secret = Config::get('servicos.food99.app_secret');
        if ($id !== '' && $secret !== '') {
            return ['id' => $id, 'secret' => $secret, 'origem' => 'ambiente', 'secret_ilegivel' => false];
        }
        try {
            $config = new ConfigRepository();
            $idSalvo = $config->get('food99_app_id');
            $cifrado = $config->get('food99_app_secret');
        } catch (\Throwable) {
            return ['id' => '', 'secret' => '', 'origem' => 'nenhuma', 'secret_ilegivel' => false];
        }
        $aberto = $cifrado === '' ? null : Segredo::decifrar($cifrado);
        return [
            'id' => $idSalvo,
            'secret' => (string) $aberto,
            'origem' => $idSalvo !== '' || $cifrado !== '' ? 'painel' : 'nenhuma',
            'secret_ilegivel' => $cifrado !== '' && $aberto === null,
        ];
    }

    public static function configurada(): bool
    {
        $c = self::credenciais();
        return $c['id'] !== '' && $c['secret'] !== '';
    }

    private static function base(): string
    {
        return rtrim(Config::get('servicos.food99.base_url') ?: self::URL, '/');
    }

    // ---------- Assinaturas ----------

    /** Webhook: didi-header-sign = md5(corpo cru . app_secret), comparado em tempo constante. Sem secret, nada vale. */
    public static function assinaturaValida(string $corpo, string $cabecalho, string $secret): bool
    {
        $recebida = strtolower(trim($cabecalho));
        return $secret !== '' && preg_match('/^[0-9a-f]{32}$/', $recebida) === 1 && hash_equals(md5($corpo . $secret), $recebida);
    }

    /**
     * "sign" das chamadas (seção Authentication & Signature Mechanism): tira os parâmetros vazios, ordena as chaves pela tabela
     * ASCII, junta "chave=valor" com "&" e põe o app_secret no fim; o sign é o md5 disso. Lista ou objeto entram como "Array",
     * como no exemplo em PHP da própria 99Food. Ainda não se sabe quais chamadas exigem (docs/99FOOD.md, seção 7).
     * @param array<string, mixed> $parametros
     */
    public static function textoDaAssinatura(array $parametros, string $secret): string
    {
        $parametros = array_filter($parametros, static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []);
        ksort($parametros, SORT_STRING);
        $pares = [];
        foreach ($parametros as $chave => $valor) {
            $pares[] = $chave . '=' . (is_array($valor) ? 'Array' : (is_bool($valor) ? ($valor ? '1' : '') : (string) $valor));
        }
        return implode('&', $pares) . $secret;
    }

    /** @param array<string, mixed> $parametros */
    public static function assinar(array $parametros, string $secret): string
    {
        return md5(self::textoDaAssinatura($parametros, $secret));
    }

    /** JSON da 99Food: os ids de 64 bits nunca viram número de ponto flutuante (passando do inteiro do PHP, ficam texto). */
    public static function lerJson(string $json): ?array
    {
        $dados = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);
        return is_array($dados) ? $dados : null;
    }

    /** Id da 99Food (pedido, loja, app): só dígitos, até 20 (64 bits sem sinal). */
    public static function idValido(string $id): bool
    {
        return preg_match('/^\d{1,20}$/', $id) === 1;
    }

    // ---------- Token da loja ----------

    /** @return array{ok:bool, status:int, errno:?int, dados:mixed, erro:?string, request_id:string, limitado:bool} */
    public function pegarToken(string $appShopId): array
    {
        return $this->autorizacao('token', $appShopId);
    }

    /** Depois de renovar, o token novo vem pelo pegarToken (a 99Food só responde true aqui). */
    public function renovarToken(string $appShopId): array
    {
        return $this->autorizacao('renovar_token', $appShopId);
    }

    private function autorizacao(string $nome, string $appShopId): array
    {
        $c = self::credenciais();
        if ($c['id'] === '' || $c['secret'] === '') {
            return self::falha('A 99Food não está configurada: faltam o App ID e o App Secret.');
        }
        if ($appShopId === '') {
            return self::falha('Falta o identificador da loja (app_shop_id).');
        }
        if (($espera = self::reservar($nome)) > 0) {
            return self::falha("A 99Food só aceita esta chamada a cada " . self::ESPERA_S[$nome] . " s. Tenta de novo em {$espera} s.", true);
        }
        // A documentação chama de "Request Path Parameters": vão na URL. A URL nunca é registrada (leva o secret).
        $consulta = http_build_query(['app_id' => $c['id'], 'app_secret' => $c['secret'], 'app_shop_id' => $appShopId]);
        return self::resultado($this->enviar('GET', self::base() . self::CAMINHOS[$nome] . '?' . $consulta, ['Accept: application/json'], null));
    }

    // ---------- Pedido ----------

    public function confirmar(string $token, string $pedidoId): array
    {
        return $this->acaoDoPedido('confirmar', $token, $pedidoId);
    }

    public function pronto(string $token, string $pedidoId): array
    {
        return $this->acaoDoPedido('pronto', $token, $pedidoId);
    }

    /**
     * Confirm Order Pickup: o cliente retirou (só na retirada, depois de confirmado ou pronto). O pedido vai para 600 (concluído).
     */
    public function retirado(string $token, string $pedidoId): array
    {
        return $this->acaoDoPedido('retirado', $token, $pedidoId);
    }

    /**
     * Get Order Details (no máximo 10 a cada 10 s). Usado para o shop_paid_money da entrega da 99Food em dinheiro, que só vem
     * depois que a 99Food chama o entregador. Os parâmetros vão na URL, como no token.
     */
    public function detalhe(string $token, string $pedidoId): array
    {
        if (!self::idValido($pedidoId)) {
            return self::falha('Número de pedido da 99Food inválido.');
        }
        self::espacar('detalhe');
        $consulta = http_build_query(['auth_token' => $token, 'order_id' => $pedidoId]);
        return self::resultado($this->enviar('GET', self::base() . self::CAMINHOS['detalhe'] . '?' . $consulta, ['Accept: application/json'], null));
    }

    /** Só na entrega da loja. */
    public function entregue(string $token, string $pedidoId): array
    {
        return $this->acaoDoPedido('entregue', $token, $pedidoId);
    }

    public function cancelar(string $token, string $pedidoId, int $motivo, string $descricao = ''): array
    {
        $descricao = trim($descricao);
        if (!isset(self::MOTIVOS_CANCELAMENTO[$motivo])) {
            return self::falha("Motivo de cancelamento que a 99Food não aceita: {$motivo}.");
        }
        if ($motivo === self::MOTIVO_OUTRO && $descricao === '') {
            return self::falha('Para "Outro motivo", escreva o motivo do cancelamento.');
        }
        $extra = ['reason_id' => $motivo];
        if ($descricao !== '') {
            $extra['reason'] = mb_substr($descricao, 0, 200);
        }
        return $this->acaoDoPedido('cancelar', $token, $pedidoId, $extra);
    }

    /**
     * Saiu para entrega, só na entrega da loja. A 99Food exige nome, sobrenome e telefone do entregador e os horários previstos
     * de coleta e de entrega (Unix, 10 dígitos).
     * @param array{nome:string, telefone:string} $entregador telefone só com dígitos, sem o +55
     */
    public function saiuParaEntrega(string $token, string $pedidoId, array $entregador, int $coletaEm, int $entregaEm): array
    {
        $nome = trim(preg_replace('/\s+/', ' ', $entregador['nome'] ?? '') ?? '');
        $telefone = preg_replace('/\D/', '', $entregador['telefone'] ?? '') ?? '';
        if ($nome === '' || $telefone === '') {
            return self::falha('A 99Food exige o nome e o telefone do entregador.');
        }
        $partes = explode(' ', $nome, 2);
        return $this->acaoDoPedido('saiu', $token, $pedidoId, [
            'courier_info' => [
                'courier_name' => $nome, 'courier_first_name' => $partes[0], 'courier_last_name' => $partes[1] ?? $partes[0],
                'courier_phone_code' => '+55', 'courier_phone' => $telefone,
            ],
            'limit_time' => ['pickup_time' => $coletaEm, 'delivery_time' => $entregaEm],
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function acaoDoPedido(string $nome, string $token, string $pedidoId, array $extra = []): array
    {
        if (!self::idValido($pedidoId)) {
            return self::falha('Número de pedido da 99Food inválido.');
        }
        self::espacar($nome);
        return $this->postar($nome, ['auth_token' => $token, 'order_id' => $pedidoId] + $extra);
    }

    // ---------- Loja ----------

    /**
     * Abre, pausa ou fecha a loja (store_status 1, 3 ou 2; 4 desfaz o "fechada hoje"). No máximo 1 por minuto. A resposta só
     * diz que o pedido foi aceito: o estado real chega depois, no webhook shopStatus.
     * @param array<string, mixed> $campos store_status, pause_time, pause_reason_code, auto_switch...
     */
    public function statusDaLoja(string $token, array $campos): array
    {
        if (($espera = self::reservar('status_loja')) > 0) {
            return self::falha("A 99Food só aceita mudar a loja uma vez por minuto. Tenta de novo em {$espera} s.", true);
        }
        return $this->postar('status_loja', ['auth_token' => $token] + $campos);
    }

    // ---------- Ligar e desligar a loja ----------

    /**
     * Get Authorization Web Page: o link (vale 7 dias) que o superadministrador da loja na 99Food abre para autorizar este
     * aplicativo. Ao autorizar, a 99Food manda o webhook shopBindStatus com o app_shop_id da loja.
     */
    public function linkDeAutorizacao(): array
    {
        $c = self::credenciais();
        if ($c['id'] === '' || $c['secret'] === '') {
            return self::falha('A 99Food não está configurada: faltam o App ID e o App Secret.');
        }
        return $this->postar('link_autorizacao', ['app_id' => $c['id']]);
    }

    /** Unbind Store: desliga a loja do aplicativo (no máximo 1 por minuto). Depois, só um link novo liga de novo. */
    public function desligarLoja(string $token): array
    {
        if (($espera = self::reservar('desligar')) > 0) {
            return self::falha("A 99Food só aceita desligar a loja uma vez por minuto. Tenta de novo em {$espera} s.", true);
        }
        return $this->postar('desligar', ['auth_token' => $token]);
    }

    // ---------- Limites ----------

    /**
     * Reserva a vez de uma chamada limitada (ESPERA_S). Devolve 0 se pode chamar agora (e marca a hora) ou quantos segundos faltam.
     * A hora fica no banco, para valer no painel e no processo de fundo ao mesmo tempo.
     */
    private static function reservar(string $nome): int
    {
        $config = new ConfigRepository();
        $chave = 'food99_chamou_' . $nome;
        $falta = (int) $config->get($chave, '0') + self::ESPERA_S[$nome] - time();
        if ($falta > 0) {
            return $falta;
        }
        $config->salvar([$chave => (string) time()]);
        return 0;
    }

    /** 5 chamadas por segundo por ação: espera o que faltar dos 200 ms desde a última do mesmo tipo neste processo. */
    private static function espacar(string $nome): void
    {
        $falta = (self::$ultimaAcao[$nome] ?? 0.0) + self::ESPACO_MS / 1000 - microtime(true);
        if ($falta > 0) {
            usleep((int) ceil($falta * 1_000_000));
        }
        self::$ultimaAcao[$nome] = microtime(true);
    }

    // ---------- Transporte ----------

    /** @param array<string, mixed> $corpo */
    private function postar(string $nome, array $corpo): array
    {
        $json = (string) json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // order_id e app_id são guardados como texto (64 bits); a 99Food espera um número (long). Só dígitos: dá para tirar as aspas.
        $json = (string) preg_replace('/"(order_id|app_id)":"(\d{1,20})"/', '"$1":$2', $json);
        return self::resultado($this->enviar('POST', self::base() . self::CAMINHOS[$nome], ['Content-Type: application/json', 'Accept: application/json'], $json));
    }

    /** @return array{ok:bool, status:int, errno:?int, dados:mixed, erro:?string, request_id:string, limitado:bool} */
    private static function falha(string $erro, bool $limitado = false): array
    {
        return ['ok' => false, 'status' => 0, 'errno' => null, 'dados' => null, 'erro' => $erro, 'request_id' => '', 'limitado' => $limitado];
    }

    /** @param array{status:int, corpo:string, erro:?string} $r */
    private static function resultado(array $r): array
    {
        if ($r['erro'] !== null) {
            return self::falha('Sem conexão com a 99Food: ' . mb_substr($r['erro'], 0, 150));
        }
        $json = self::lerJson($r['corpo']) ?? [];
        $errno = isset($json['errno']) && is_numeric($json['errno']) ? (int) $json['errno'] : null;
        $ok = $r['status'] >= 200 && $r['status'] < 300 && $errno === 0;
        return [
            'ok' => $ok,
            'status' => $r['status'],
            'errno' => $errno,
            'dados' => $json['data'] ?? null,
            'erro' => $ok ? null : self::erroLegivel($r['status'], $errno, (string) ($json['errmsg'] ?? '')),
            'request_id' => mb_substr((string) ($json['requestId'] ?? ''), 0, 80),
            'limitado' => false,
        ];
    }

    /** Mensagem para o painel. Nunca inclui credencial nem token. */
    private static function erroLegivel(int $status, ?int $errno, string $mensagem): string
    {
        $mensagem = mb_substr(preg_replace('/\s+/', ' ', $mensagem) ?? '', 0, 200);
        return match (true) {
            $errno === 10002 => 'A 99Food recusou os dados enviados (10002)' . ($mensagem !== '' ? ": {$mensagem}" : '.'),
            in_array($errno, [10100, 10101], true) => "A loja não tem acesso liberado na 99Food ({$errno}). Confira se ela foi ligada ao aplicativo.",
            $errno === self::ERRNO_TOKEN_VENCIDO => 'O token da loja na 99Food venceu (10102). Ele é renovado sozinho.',
            $errno === 10103 => 'A 99Food não renovou o token da loja (10103). Tenta de novo sozinho.',
            in_array($errno, [14103, 14105, 14106], true) => "A 99Food não aceitou o App ID ou o App Secret ({$errno}). Confira FOOD99_APP_ID e FOOD99_APP_SECRET.",
            $errno === 10001, $status >= 500 => 'A 99Food está com instabilidade (' . ($errno ?? $status) . '). Tenta de novo sozinho.',
            $status === 429 => 'Muitas chamadas à 99Food em pouco tempo (429). Tenta de novo sozinho.',
            $errno !== null => "99Food errno {$errno}" . ($mensagem !== '' ? ": {$mensagem}" : '.'),
            default => "A 99Food respondeu {$status} sem errno.",
        };
    }

    /** @param list<string> $cabecalhos @return array{status:int, corpo:string, erro:?string} */
    private function enviar(string $metodo, string $url, array $cabecalhos, ?string $corpo): array
    {
        return ($this->transporte ?? self::$transportePadrao ?? self::curl(...))($metodo, $url, $cabecalhos, $corpo);
    }

    /** @param list<string> $cabecalhos @return array{status:int, corpo:string, erro:?string} */
    private static function curl(string $metodo, string $url, array $cabecalhos, ?string $corpo): array
    {
        $conexao = curl_init($url);
        $opcoes = [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $cabecalhos,
        ];
        if ($corpo !== null) {
            $opcoes[CURLOPT_POSTFIELDS] = $corpo;
        }
        curl_setopt_array($conexao, $opcoes);
        $resposta = curl_exec($conexao);
        return [
            'status' => (int) curl_getinfo($conexao, CURLINFO_RESPONSE_CODE),
            'corpo' => $resposta === false ? '' : (string) $resposta,
            'erro' => $resposta === false ? curl_error($conexao) : null,
        ];
    }
}
