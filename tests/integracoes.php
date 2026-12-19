<?php
// Testes do iFood (D76 a D78) e do agente de impressão (D79 a D81).
// Rodar (na raiz do projeto):   php -d extension=pdo_sqlite tests/integracoes.php        (SQLite, segundos)
//                               php -d extension=pdo_sqlite tests/integracoes.php pg     (Postgres/Neon, num schema temporário)
// Usa um banco SQLite temporário e um "iFood de mentira" (transporte HTTP falso): nada sai para a internet.
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

// Erro não tratado no meio da suíte: o tratador do sistema mostraria a página de erro e sairia com código 0, e o CI daria
// a suíte por aprovada sem ter rodado o resto (aconteceu até a D164). Aqui a suíte para com código 1 e diz onde parou.
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "\nA SUÍTE PAROU NO MEIO: " . get_class($e) . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
});

use App\Core\Banco;
use App\Core\Env;
use App\Integrations\Food99\Food99;
use App\Integrations\Food99\Food99Api;
use App\Integrations\Ifood\Ifood;
use App\Integrations\Ifood\IfoodApi;
use App\Integrations\Impressao\AgenteImpressao;
use App\Integrations\Impressao\Instalador;
use App\Integrations\Impressao\Comanda;
use App\Repositories\ConfigRepository;
use App\Repositories\PedidoRepository;
use App\Services\PedidoService;

// Banco dos testes. Padrão: um SQLite temporário. Com o argumento "pg" e TEST_DATABASE_URL (a connection string do Neon, no .env),
// a mesma suíte roda no Postgres de verdade, num schema que ela cria e apaga no fim: os dados reais não são tocados.
$urlPgTeste = Env::get('TEST_DATABASE_URL');
$emPg = in_array('pg', $argv ?? [], true);
if ($emPg && $urlPgTeste === '') {
    fwrite(STDERR, "Para testar no Postgres, defina TEST_DATABASE_URL no .env (a connection string do Neon).
");
    exit(1);
}
if ($emPg) {
    $urlDireta = (string) preg_replace('/-pooler(?=\.)/', '', $urlPgTeste);   // a criação do schema pede conexão direta, não o pooler
    $schemaDeTeste = 'teste_' . bin2hex(random_bytes(5));
    Env::definir('DATABASE_URL', $urlDireta);
    [$dsn, $usuario, $senha] = Banco::dadosDoPostgres();
    $adminPg = new PDO($dsn, $usuario, $senha, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $adminPg->exec("CREATE SCHEMA \"{$schemaDeTeste}\"");
    register_shutdown_function(static function () use ($adminPg, $schemaDeTeste): void {
        $adminPg->exec("DROP SCHEMA IF EXISTS \"{$schemaDeTeste}\" CASCADE");
    });
    Env::definir('DB_DRIVER', 'pgsql');
    Env::definir('DB_PG_SCHEMA', $schemaDeTeste);
    echo "Rodando no Postgres (schema temporário {$schemaDeTeste}).
";
} else {
    $banco = sys_get_temp_dir() . '/familiamassas-integracoes-' . bin2hex(random_bytes(4)) . '.sqlite';
    Env::definir('DB_DRIVER', 'sqlite');
    Env::definir('DB_SQLITE_PATH', $banco);
    register_shutdown_function(static function () use ($banco): void {
        foreach ([$banco, $banco . '-wal', $banco . '-shm'] as $arquivo) {
            @unlink($arquivo);
        }
    });
}

$falhas = 0;
$total = 0;
function conferir(string $descricao, mixed $obtido, mixed $esperado): void
{
    global $falhas, $total;
    $total++;
    if ($obtido === $esperado) {
        echo "  ok    {$descricao}\n";
        return;
    }
    $falhas++;
    echo "  FALHA {$descricao}\n        esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n        obtido:   " . json_encode($obtido, JSON_UNESCAPED_UNICODE) . "\n";
}
function codigoDoErro(callable $acao): string
{
    try {
        $acao();
        return 'sem erro';
    } catch (App\Core\ErroHttp $e) {
        return $e->status . ' ' . $e->codigo;
    }
}

$pdo = Banco::conexao();
$pedidos = new PedidoRepository();
$config = new ConfigRepository();

/** Pedido comum (cardápio), direto no repositório: os testes não dependem do horário da loja. */
$pedidoComum = static function (string $origem = 'cardapio') use ($pedidos): int {
    return $pedidos->criar([
        'cliente_nome' => 'Ana', 'cliente_telefone' => '5511912345678', 'tipo' => 'retirada', 'mesa' => null,
        'endereco_rua' => null, 'endereco_numero' => null, 'endereco_bairro' => null, 'endereco_complemento' => null, 'endereco_referencia' => null,
        'entrega_lat' => null, 'entrega_lng' => null, 'pagamento' => 'pix', 'troco_para_centavos' => null, 'observacoes' => '',
        'subtotal_centavos' => 2490, 'taxa_entrega_centavos' => 0, 'total_centavos' => 2490, 'origem' => $origem,
    ], [['item_id' => null, 'tipo' => 'simples', 'nome' => 'Carbonara', 'quantidade' => 1, 'preco_unit_centavos' => 2490, 'montagem' => null, 'observacoes' => '']])['id'];
};

/** Pedido no formato do iFood (GET /order/v1.0/orders/{id}). */
$pedidoIfood = static function (string $id, array $mudar = []): array {
    return array_replace_recursive([
        'id' => $id, 'displayId' => '4821', 'orderType' => 'DELIVERY', 'orderTiming' => 'IMMEDIATE', 'salesChannel' => 'IFOOD',
        'createdAt' => '2026-11-16T19:00:00.000Z', 'merchant' => ['id' => 'loja-1', 'name' => 'Família Massas'],
        'customer' => ['id' => 'c1', 'name' => 'Bruno Lima', 'phone' => ['number' => '0800 705 0050', 'localizer' => '12345678']],
        'items' => [
            ['index' => 1, 'name' => 'Penne à bolonhesa', 'externalCode' => '2', 'quantity' => 2, 'unitPrice' => 30.0, 'optionsPrice' => 4.0, 'totalPrice' => 68.0,
             'observations' => 'Sem cebola', 'options' => [['name' => 'Bacon extra', 'quantity' => 1, 'unitPrice' => 4.0, 'price' => 4.0]]],
            ['index' => 2, 'name' => 'Refrigerante lata', 'quantity' => 1, 'unitPrice' => 6.5, 'totalPrice' => 6.5, 'options' => []],
        ],
        'total' => ['subTotal' => 74.5, 'deliveryFee' => 7.99, 'benefits' => 0, 'orderAmount' => 82.49, 'additionalFees' => 0],
        'payments' => ['prepaid' => 82.49, 'pending' => 0, 'methods' => [['value' => 82.49, 'currency' => 'BRL', 'method' => 'CREDIT', 'type' => 'ONLINE', 'prepaid' => true, 'card' => ['brand' => 'VISA']]]],
        'delivery' => ['mode' => 'DEFAULT', 'deliveredBy' => 'IFOOD', 'observations' => 'Interfone 31', 'pickupCode' => '5521',
            'deliveryAddress' => ['streetName' => 'Rua das Laranjeiras', 'streetNumber' => '250', 'neighborhood' => 'Centro', 'complement' => 'Apto 31',
                'reference' => 'Perto da padaria', 'coordinates' => ['latitude' => -23.5505, 'longitude' => -46.6333]]],
    ], $mudar);
};

// ---------- iFood de mentira ----------
// Cada chamada fica em $chamadas; as respostas vêm de $respostas (caminho → função). O padrão é 202 vazio (as ações).
$chamadas = [];
$respostas = [];
$transporte = static function (string $metodo, string $url, array $cabecalhos, ?string $corpo) use (&$chamadas, &$respostas): array {
    $caminho = (string) parse_url($url, PHP_URL_PATH);
    $chamadas[] = ['metodo' => $metodo, 'caminho' => $caminho, 'corpo' => $corpo, 'cabecalhos' => $cabecalhos];
    foreach ($respostas as $padrao => $resposta) {
        if (preg_match($padrao, $caminho) === 1) {
            return $resposta($corpo);
        }
    }
    return ['status' => 202, 'corpo' => '', 'erro' => null];
};
$json = static fn (mixed $dados, int $status = 200): array => ['status' => $status, 'corpo' => (string) json_encode($dados), 'erro' => null];
IfoodApi::trocarTransportePadrao($transporte);   // o PedidoService cria o seu Ifood: também precisa do iFood de mentira
$api = new IfoodApi($transporte);
$ifood = new Ifood($api);
// (Closures com "use (&...)": uma função-seta copiaria a lista no momento em que foi criada.)
$caminhos = static function () use (&$chamadas): array {
    return array_map(static fn (array $c): string => $c['metodo'] . ' ' . $c['caminho'], $chamadas);
};
$zerar = static function () use (&$chamadas): void {
    $chamadas = [];
};
$liberarCiclo = static fn () => $pdo->exec('UPDATE ifood_conexao SET proximo_polling_em = NULL');

echo "\nIFOOD: PEDIDO DO APP VIRA PEDIDO DO KANBAN\n";
[$p, $itens, $extra] = Ifood::converter($pedidoIfood('uuid-1'));
conferir('Entrega com o endereço do iFood', [$p['tipo'], $p['endereco_rua'], $p['endereco_numero'], $p['endereco_bairro'], $p['endereco_complemento']], ['entrega', 'Rua das Laranjeiras', '250', 'Centro', 'Apto 31']);
conferir('Valores do iFood em centavos (subtotal, taxa, total)', [$p['subtotal_centavos'], $p['taxa_entrega_centavos'], $p['total_centavos']], [7450, 799, 8249]);
conferir('Item com complemento: preço por unidade com o complemento', [$itens[0]['quantidade'], $itens[0]['preco_unit_centavos']], [2, 3400]);
conferir('Complementos e observação do item viram a observação', $itens[0]['observacoes'], '1x Bacon extra · Obs: Sem cebola');
conferir('O 0800 do iFood não vira cadastro de cliente', $p['cliente_telefone'], '');
conferir('Pago online, número do app, localizador e código de coleta', [$extra['pago_online'], $extra['display_id'], $extra['localizador'], $extra['codigo_coleta'], $extra['entregue_por']], [true, '4821', '12345678', '5521', 'IFOOD']);
conferir('Texto do pagamento: pago online, com a bandeira do cartão e o valor', $extra['pagamento_texto'], 'Pago online no iFood: Crédito VISA R$ 82,49');
conferir('Pedido pago online: nada a cobrar', Ifood::aCobrarCentavos($pedidoIfood('x')), 0);
[$p2, , $extra2] = Ifood::converter($pedidoIfood('uuid-2', [
    'orderType' => 'TAKEOUT', 'delivery' => null,
    'payments' => ['prepaid' => 0, 'pending' => 82.49, 'methods' => [['value' => 82.49, 'method' => 'CASH', 'type' => 'OFFLINE', 'prepaid' => false, 'cash' => ['changeFor' => 100]]]],
]));
conferir('Retirada em dinheiro: cobrar na hora, com troco', [$p2['tipo'], $p2['pagamento'], $p2['troco_para_centavos'], $extra2['pago_online']], ['retirada', 'dinheiro', 10000, false]);
conferir('Texto do pagamento a cobrar: sem bandeira em dinheiro, com o troco e quanto levar', $extra2['pagamento_texto'], 'Cobrar na entrega: Dinheiro R$ 82,49 · troco para R$ 100,00 (levar R$ 17,51)');
conferir('Valor a cobrar vem de payments.pending', Ifood::detalhesDoPedido($pedidoIfood('x', ['payments' => ['prepaid' => 0, 'pending' => 82.49]]))['a_cobrar_centavos'], 8249);

echo "\nIFOOD: CONEXÃO (aplicativo centralizado e distribuído)\n";
conferir('Sem credenciais: modo simulado', [IfoodApi::configurada(), $ifood->situacao()['modo']], [false, 'simulado']);
conferir('Conectar sem credenciais é recusado', codigoDoErro(fn () => $ifood->conectar()), '409 ifood_sem_credenciais');
Env::definir('IFOOD_CLIENT_ID', 'cliente-teste');
Env::definir('IFOOD_CLIENT_SECRET', 'segredo-que-nao-pode-vazar');
Env::definir('IFOOD_TIPO_APP', 'distribuido');
$respostas = [
    '#/oauth/userCode$#' => fn () => $json(['userCode' => 'ABCD-1234', 'authorizationCodeVerifier' => 'verif-1', 'verificationUrlComplete' => 'https://portal.ifood.com.br/apps/code?c=ABCD-1234', 'expiresIn' => 600]),
    '#/oauth/token$#' => fn (?string $corpo) => str_contains((string) $corpo, 'authorizationCode=COD-OK')
        ? $json(['accessToken' => 'token-1', 'refreshToken' => 'refresh-1', 'expiresIn' => 21600])
        : (str_contains((string) $corpo, 'grantType=refresh_token') ? $json(['accessToken' => 'token-2', 'refreshToken' => 'refresh-2', 'expiresIn' => 21600]) : $json(['error' => ['message' => 'invalid code']], 401)),
    '#/merchant/v1.0/merchants$#' => fn () => $json([['id' => 'loja-1', 'name' => 'Família Massas']]),
];
$s = $ifood->conectar();
conferir('Distribuído: o painel recebe o código para o Portal do Parceiro', [$s['estado'], $s['codigo']['user_code'] ?? null], ['aguardando_codigo', 'ABCD-1234']);
conferir('O pedido de código manda só o clientId', $chamadas[0]['corpo'], 'clientId=cliente-teste');
conferir('Código de autorização errado: erro legível, sem a credencial', codigoDoErro(fn () => $ifood->autorizar('COD-ERRADO')), '502 ifood_autorizacao');
$s = $ifood->autorizar('COD-OK');
conferir('Código certo: conectado e com a loja descoberta', [$s['estado'], $s['loja']], ['conectado', ['id' => 'loja-1', 'nome' => 'Família Massas']]);
$tokenFoiTrocado = $chamadas[array_key_last(array_filter($chamadas, static fn (array $c): bool => str_ends_with($c['caminho'], '/oauth/token')))]['corpo'];
conferir('A troca do código leva o verificador do mesmo pedido', str_contains($tokenFoiTrocado, 'authorizationCodeVerifier=verif-1') && str_contains($tokenFoiTrocado, 'grantType=authorization_code'), true);
$situacaoTexto = json_encode($ifood->situacao());
conferir('A situação do painel não leva token nem segredo', [str_contains($situacaoTexto, 'token-1'), str_contains($situacaoTexto, 'refresh-1'), str_contains($situacaoTexto, 'segredo')], [false, false, false]);
$pdo->exec("UPDATE ifood_conexao SET token_expira_em = '2000-01-01 00:00:00'");
$zerar();
$respostas['#events:polling$#'] = fn () => ['status' => 204, 'corpo' => '', 'erro' => null];
$liberarCiclo();
$ifood->ciclo();
conferir('Token vencido: renova com o refresh token antes do polling', $caminhos(), ['POST /authentication/v1.0/oauth/token', 'GET /events/v1.0/events:polling']);
conferir('O polling usa o token novo e filtra pela loja', [in_array('Authorization: Bearer token-2', $chamadas[1]['cabecalhos'], true), in_array('x-polling-merchants: loja-1', $chamadas[1]['cabecalhos'], true)], [true, true]);

echo "\nIFOOD: CICLO (polling, pedido novo, confirmação e eventos repetidos)\n";
$eventos = [
    ['id' => 'ev-1', 'code' => 'PLC', 'fullCode' => 'PLACED', 'orderId' => 'uuid-10', 'merchantId' => 'loja-1', 'createdAt' => '2026-11-16T19:00:00Z'],
    ['id' => 'ev-1', 'code' => 'PLC', 'fullCode' => 'PLACED', 'orderId' => 'uuid-10', 'merchantId' => 'loja-1', 'createdAt' => '2026-11-16T19:00:00Z'],
];
$respostas['#events:polling$#'] = static function () use (&$eventos, $json): array {
    return $json($eventos);
};
$respostas['#/order/v1.0/orders/uuid-10$#'] = fn () => $json($pedidoIfood('uuid-10'));
$zerar();
$liberarCiclo();
$r = $ifood->cicloSeHora();
conferir('O ciclo rodou e criou um pedido só (evento repetido no mesmo lote)', [$r['rodou'], $r['pedidos']], [true, 1]);
$novo = $pedidos->porId((int) $pdo->query("SELECT pedido_id FROM ifood_pedidos WHERE ifood_id = 'uuid-10'")->fetchColumn());
conferir('Pedido no Kanban com origem iFood, status novo e o bloco do iFood', [$novo['origem'], $novo['status'], $novo['ifood']['display_id'], $novo['ifood']['pago_online']], ['ifood', 'novo', '4821', true]);
conferir('Confirmado no iFood na hora (confirmação automática)', in_array('POST /order/v1.0/orders/uuid-10/confirm', $caminhos(), true), true);
conferir('Depois de confirmar, o pedido mostra a etapa do iFood', [$novo['ifood']['confirmado'], $novo['ifood']['status']], [true, 'CONFIRMED']);
$ack = array_values(array_filter($chamadas, static fn (array $c): bool => str_ends_with($c['caminho'], '/events/acknowledgment')));
conferir('Os eventos lidos são confirmados (acknowledgment) com o id de cada um, sem repetir', json_decode((string) ($ack[0]['corpo'] ?? '[]'), true), [['id' => 'ev-1']]);
conferir('Ciclo de novo antes de 30 s: não roda (trava no banco)', $ifood->cicloSeHora()['rodou'], false);
$liberarCiclo();
$ifood->cicloSeHora();
conferir('O iFood manda o mesmo evento de novo: nenhum pedido duplicado', (int) $pdo->query("SELECT COUNT(*) FROM ifood_pedidos WHERE ifood_id = 'uuid-10'")->fetchColumn(), 1);

// Pedido que o iFood não deixou ler agora: o evento NÃO é confirmado, para voltar no próximo polling.
$eventos = [['id' => 'ev-2', 'fullCode' => 'PLACED', 'orderId' => 'uuid-11']];
$respostas['#/order/v1.0/orders/uuid-11$#'] = fn () => $json(['message' => 'instável'], 503);
$zerar();
$liberarCiclo();
$ifood->ciclo();
conferir('Pedido que não deu para ler: evento sem acknowledgment (volta no próximo polling)', in_array('POST /events/v1.0/events/acknowledgment', $caminhos(), true), false);
$respostas['#/order/v1.0/orders/uuid-11$#'] = fn () => $json($pedidoIfood('uuid-11', ['displayId' => '4822']));
$liberarCiclo();
$ifood->ciclo();
conferir('No polling seguinte o pedido entra', (int) $pdo->query("SELECT COUNT(*) FROM ifood_pedidos WHERE ifood_id = 'uuid-11'")->fetchColumn(), 1);

echo "\nIFOOD: KANBAN → IFOOD E IFOOD → KANBAN\n";
$servico = new PedidoService();
$dono = ['id' => 1, 'perfil' => 'admin'];
$zerar();
$servico->mudarStatus($novo['id'], 'em_preparo', null, $dono);
conferir('"Iniciar preparo" avisa o iFood (startPreparation)', $caminhos(), ['POST /order/v1.0/orders/uuid-10/startPreparation']);
conferir('Ação sem corpo vai sem corpo (com "[]" o iFood real respondeu 400 no readyToPickup)', $chamadas[0]['corpo'], null);
$zerar();
$servico->mudarStatus($novo['id'], 'pronto', null, $dono);
conferir('"Marcar pronto" com entregador do iFood: readyToPickup', $caminhos(), ['POST /order/v1.0/orders/uuid-10/readyToPickup']);
$zerar();
$servico->mudarStatus($novo['id'], 'saiu_entrega', null, $dono);
conferir('"Saiu para entrega" com entregador do iFood: não manda dispatch (o iFood marca sozinho)', $caminhos(), []);

$outro = (int) $pdo->query("SELECT pedido_id FROM ifood_pedidos WHERE ifood_id = 'uuid-11'")->fetchColumn();
$zerar();
$respostas['#/uuid-11/cancellationReasons$#'] = fn () => $json([['cancelCodeId' => '501', 'description' => 'Problemas no sistema'], ['cancelCodeId' => '503', 'description' => 'Item indisponível']]);
$servico->mudarStatus($outro, 'cancelado', 'Item indisponível', $dono, '503');
$cancelamento = array_values(array_filter($chamadas, static fn (array $c): bool => str_ends_with($c['caminho'], '/requestCancellation')))[0] ?? null;
conferir('Cancelar: consulta os motivos aceitos para o pedido (cancellationReasons) antes de cancelar', $caminhos(), ['GET /order/v1.0/orders/uuid-11/cancellationReasons', 'POST /order/v1.0/orders/uuid-11/requestCancellation']);
conferir('Cancelar: usa o código escolhido da lista do iFood, com o motivo escrito', json_decode((string) ($cancelamento['corpo'] ?? ''), true), ['reason' => 'Item indisponível', 'cancellationCode' => '503']);
$ifood->importar($pedidoIfood('uuid-14', ['displayId' => '4825']));
$quatorze = (int) $pdo->query("SELECT pedido_id FROM ifood_pedidos WHERE ifood_id = 'uuid-14'")->fetchColumn();
$respostas['#/uuid-14/cancellationReasons$#'] = fn () => $json([['cancelCodeId' => '501', 'description' => 'Problemas no sistema'], ['cancelCodeId' => '509', 'description' => 'Dificuldades internas']]);
$zerar();
$servico->mudarStatus($quatorze, 'cancelado', 'Qualquer', $dono, '999');
$cancelamento = array_values(array_filter($chamadas, static fn (array $c): bool => str_ends_with($c['caminho'], '/requestCancellation')))[0] ?? null;
conferir('Código fora da lista do pedido: troca pelo 509 (se existir) em vez de mandar um código que o iFood recusa', json_decode((string) ($cancelamento['corpo'] ?? ''), true)['cancellationCode'] ?? null, '509');
$motivos = $ifood->motivosDeCancelamento($quatorze);
conferir('A tela pode pedir a lista de motivos do pedido', [$motivos['origem'], array_column($motivos['motivos'], 'codigo')], ['ifood', ['501', '509']]);

// Cancelado no iFood (pelo cliente ou pelo próprio iFood): o cartão sai do quadro.
$eventos = [['id' => 'ev-3', 'fullCode' => 'CANCELLED', 'orderId' => 'uuid-12']];
$respostas['#/order/v1.0/orders/uuid-12$#'] = fn () => $json($pedidoIfood('uuid-12', ['displayId' => '4823']));
$ifood->importar($pedidoIfood('uuid-12', ['displayId' => '4823']));
$liberarCiclo();
$ifood->ciclo();
$cancelado = $pedidos->porId((int) $pdo->query("SELECT pedido_id FROM ifood_pedidos WHERE ifood_id = 'uuid-12'")->fetchColumn());
conferir('Evento CANCELLED: o pedido é cancelado no Kanban com o motivo', [$cancelado['status'], end($cancelado['historico'])['motivo']], ['cancelado', 'Cancelado no iFood']);
$eventos = [['id' => 'ev-4', 'fullCode' => 'CONCLUDED', 'orderId' => 'uuid-10']];
$liberarCiclo();
$ifood->ciclo();
conferir('Evento CONCLUDED: o pedido é concluído no Kanban', $pedidos->porId($novo['id'])['status'], 'concluido');

// Ação que falha: tenta de novo; erro que não adianta repetir (404) desiste na hora.
$terceiro = $ifood->importar($pedidoIfood('uuid-13', ['displayId' => '4824', 'delivery' => ['deliveredBy' => 'MERCHANT']]))['id'];
$respostas['#/uuid-13/startPreparation$#'] = fn () => $json(['message' => 'fora do ar'], 500);
$servico->mudarStatus($terceiro, 'em_preparo', null, $dono);
$acao = $pdo->query("SELECT estado, tentativas FROM ifood_acoes WHERE pedido_id = {$terceiro} AND acao = 'startPreparation'")->fetch();
conferir('iFood fora do ar: a etapa fica na fila para tentar de novo', [$acao['estado'], (int) $acao['tentativas']], ['pendente', 1]);
$respostas['#/uuid-13/startPreparation$#'] = fn () => $json([], 202);
$pdo->exec("UPDATE ifood_acoes SET proxima_em = '2000-01-01 00:00:00' WHERE pedido_id = {$terceiro}");
$ifood->processarAcoes(5);
conferir('Na nova tentativa a etapa vai', $pdo->query("SELECT estado FROM ifood_acoes WHERE pedido_id = {$terceiro} AND acao = 'startPreparation'")->fetchColumn(), 'feita');
$respostas['#/uuid-13/readyToPickup$#'] = fn () => $json([], 202);
$respostas['#/uuid-13/dispatch$#'] = fn () => $json(['message' => 'order not found'], 404);
$zerar();
$servico->mudarStatus($terceiro, 'pronto', null, $dono);
conferir('Entrega própria: "Marcar pronto" já avisa readyToPickup (o dispatch só vale depois dele)', $caminhos(), ['POST /order/v1.0/orders/uuid-13/readyToPickup']);
$zerar();
$servico->mudarStatus($terceiro, 'saiu_entrega', null, $dono);
conferir('Entrega própria: "Saiu para entrega" manda dispatch, sem repetir o readyToPickup', $caminhos(), ['POST /order/v1.0/orders/uuid-13/dispatch']);
conferir('readyToPickup foi enviado uma vez só', $pdo->query("SELECT COUNT(*) FROM ifood_acoes WHERE pedido_id = {$terceiro} AND acao = 'readyToPickup' AND estado = 'feita'")->fetchColumn(), 1);
conferir('Erro 404 do iFood: desiste na hora e o cartão mostra a falha', [$pdo->query("SELECT estado FROM ifood_acoes WHERE pedido_id = {$terceiro} AND acao = 'dispatch'")->fetchColumn(), $pedidos->porId($terceiro)['ifood']['falhas']], ['falhou', 1]);

echo "\nIFOOD: REGRAS DA DOCUMENTAÇÃO (retry, ordem, outro sistema, token, loja, cupons)\n";
$sucessoPolling = $respostas['#events:polling$#'];

// 404 ao ler o pedido logo depois do evento: tenta de novo por até 10 minutos e só então desiste.
$eventos = [['id' => 'ev-g1', 'fullCode' => 'PLACED', 'orderId' => 'uuid-16', 'createdAt' => '2026-11-16T19:00:00Z']];
$respostas['#/order/v1.0/orders/uuid-16$#'] = fn () => $json(['message' => 'not found'], 404);
$zerar();
$ifood->ciclo();
conferir('Pedido com 404 logo após o evento: sem acknowledgment (o iFood manda retry por até 10 min)', [in_array('POST /events/v1.0/events/acknowledgment', $caminhos(), true), str_starts_with((string) $pdo->query("SELECT resultado FROM ifood_eventos WHERE id = 'ev-g1'")->fetchColumn(), 'buscando:')], [false, true]);
$respostas['#/order/v1.0/orders/uuid-16$#'] = fn () => $json($pedidoIfood('uuid-16', ['displayId' => '4827']));
$ifood->ciclo();
conferir('No polling seguinte o pedido aparece e entra (o evento guardado como "buscando" é reaproveitado)', [(int) $pdo->query("SELECT COUNT(*) FROM ifood_pedidos WHERE ifood_id = 'uuid-16'")->fetchColumn(), $pdo->query("SELECT resultado FROM ifood_eventos WHERE id = 'ev-g1'")->fetchColumn()], [1, 'pedido_criado']);
$eventos = [['id' => 'ev-g2', 'fullCode' => 'PLACED', 'orderId' => 'uuid-17', 'createdAt' => '2026-11-16T19:00:00Z']];
$respostas['#/order/v1.0/orders/uuid-17$#'] = fn () => $json(['message' => 'not found'], 404);
$ifood->ciclo();
$pdo->exec("UPDATE ifood_eventos SET resultado = 'buscando:" . (time() - 700) . "' WHERE id = 'ev-g2'");
$zerar();
$ifood->ciclo();
conferir('Passados 10 minutos: desiste e confirma o evento (evita "strike" por evento sem confirmação)', [in_array('POST /events/v1.0/events/acknowledgment', $caminhos(), true), $pdo->query("SELECT resultado FROM ifood_eventos WHERE id = 'ev-g2'")->fetchColumn()], [true, 'desistiu_busca']);

// Eventos fora de ordem: processados pela hora de criação.
$eventos = [
    ['id' => 'ev-o2', 'code' => 'RTP', 'orderId' => 'uuid-15', 'createdAt' => '2026-11-16T19:00:05Z'],
    ['id' => 'ev-o1', 'fullCode' => 'PLACED', 'orderId' => 'uuid-15', 'createdAt' => '2026-11-16T19:00:00Z'],
];
$respostas['#/order/v1.0/orders/uuid-15$#'] = fn () => $json($pedidoIfood('uuid-15', ['displayId' => '4826']));
$ifood->ciclo();
$id15 = (int) $pdo->query("SELECT pedido_id FROM ifood_pedidos WHERE ifood_id = 'uuid-15'")->fetchColumn();
conferir('Eventos fora de ordem (pronto antes de novo): o pedido entra e depois vai para Pronto', [$id15 > 0, $id15 > 0 ? $pedidos->porId($id15)['status'] : null], [true, 'pronto']);

// Outro sistema (Gestor de Pedidos do iFood) muda a etapa: o quadro acompanha, só para frente, sem avisar o iFood de volta.
$eventos = [['id' => 'ev-d1', 'fullCode' => 'DISPATCHED', 'orderId' => 'uuid-15', 'createdAt' => '2026-11-16T19:00:06Z']];
$zerar();
$ifood->ciclo();
conferir('DISPATCHED feito pelo Gestor de Pedidos: o quadro vai para "Saiu para entrega"', $pedidos->porId($id15)['status'], 'saiu_entrega');
conferir('...e o app não manda nada de volta ao iFood (só polling e confirmação do evento)', $caminhos(), ['GET /events/v1.0/events:polling', 'POST /events/v1.0/events/acknowledgment']);
$eventos = [['id' => 'ev-d2', 'code' => 'PRS', 'orderId' => 'uuid-15', 'createdAt' => '2026-11-16T19:00:07Z']];
$ifood->ciclo();
conferir('Evento de uma etapa anterior (PRS, pelo código curto) não faz o pedido voltar', $pedidos->porId($id15)['status'], 'saiu_entrega');
$eventos = [['id' => 'ev-h1', 'code' => 'HSD', 'orderId' => 'uuid-15', 'createdAt' => '2026-11-16T19:00:08Z']];
$ifood->ciclo();
conferir('Disputa aberta pelo cliente: o cartão avisa para responder no Gestor de Pedidos', [str_contains((string) (Ifood::dadosDosPedidos([$id15])[$id15]['alerta'] ?? ''), 'disputa'), Ifood::dadosDosPedidos([$id15])[$id15]['rotulo']], [true, 'Disputa aberta']);
$eventos = [];

// Token: renova só quando venceu, espera depois de uma falha e renova depois de um 401.
$guardado = $respostas['#/oauth/token$#'];
$conexaoAgora = static fn (): array => $pdo->query('SELECT * FROM ifood_conexao WHERE id = 1')->fetch();
$chamadasDeToken = static function () use (&$chamadas): int {
    return count(array_filter($chamadas, static fn (array $c): bool => str_ends_with($c['caminho'], '/oauth/token')));
};
$config->salvar(['ifood_token_espera_ate' => '0']);
$pdo->exec("UPDATE ifood_conexao SET token_expira_em = '" . gmdate('Y-m-d H:i:s', time() + 120) . "'");
$zerar();
$ifood->ciclo();
conferir('Token ainda válido (faltando 2 minutos): não renova antes da hora', $chamadasDeToken(), 0);
$pdo->exec("UPDATE ifood_conexao SET token_expira_em = '2000-01-01 00:00:00'");
$respostas['#/oauth/token$#'] = fn () => $json(['error' => ['message' => 'instável']], 500);
$zerar();
$ifood->ciclo();
$ifood->ciclo();
conferir('Token vencido e a renovação falhou: espera 2 minutos em vez de insistir a cada polling', $chamadasDeToken(), 1);
$respostas['#/oauth/token$#'] = $guardado;
$config->salvar(['ifood_token_espera_ate' => '0']);
$zerar();
$ifood->ciclo();
conferir('Passada a espera, renova (uma chamada) e o polling segue', [$chamadasDeToken(), in_array('GET /events/v1.0/events:polling', $caminhos(), true)], [1, true]);
$config->salvar(['ifood_token_renovado_em' => (string) (time() - 1000)]);
$respostas['#events:polling$#'] = fn () => $json(['error' => ['message' => 'token expirado']], 401);
$ifood->ciclo();
conferir('O iFood respondeu 401 no polling: o token é dado como vencido', $conexaoAgora()['token_expira_em'] < gmdate('Y-m-d H:i:s'), true);
$respostas['#events:polling$#'] = $sucessoPolling;
$zerar();
$ifood->ciclo();
conferir('...e o ciclo seguinte pede um token novo', $chamadasDeToken(), 1);
$pdo->exec("UPDATE ifood_conexao SET token_expira_em = '2000-01-01 00:00:00'");
$config->salvar(['ifood_token_renovado_em' => (string) time(), 'ifood_token_espera_ate' => '0']);
$respostas['#events:polling$#'] = fn () => $json(['error' => ['message' => 'token expirado']], 401);
$ifood->ciclo();
$respostas['#events:polling$#'] = $sucessoPolling;
$pdo->exec("UPDATE ifood_conexao SET token_expira_em = '" . gmdate('Y-m-d H:i:s', time() + 3600) . "'");
$config->salvar(['ifood_token_renovado_em' => (string) time()]);
$respostas['#events:polling$#'] = fn () => $json(['error' => ['message' => 'token expirado']], 401);
$ifood->ciclo();
conferir('401 logo depois de renovar: não invalida de novo (evita pedir token a cada 30 s)', $conexaoAgora()['token_expira_em'] > gmdate('Y-m-d H:i:s'), true);
$respostas['#events:polling$#'] = $sucessoPolling;

// Conectado sem loja (a permissão do lojista leva até 10 minutos para valer): procura de novo sozinho.
$pdo->exec('UPDATE ifood_conexao SET merchant_id = NULL, merchant_nome = NULL');
$config->salvar(['ifood_busca_loja_em' => '0']);
conferir('Conectado sem loja: a tela avisa', $ifood->situacao()['sem_loja'], true);
$zerar();
$ifood->ciclo();
conferir('O ciclo procura a loja de novo e a encontra', [in_array('GET /merchant/v1.0/merchants', $caminhos(), true), $conexaoAgora()['merchant_id']], [true, 'loja-1']);
$zerar();
$pdo->exec('UPDATE ifood_conexao SET merchant_id = NULL');
$ifood->ciclo();
conferir('Mas só uma vez por minuto', in_array('GET /merchant/v1.0/merchants', $caminhos(), true), false);
$pdo->exec("UPDATE ifood_conexao SET merchant_id = 'loja-1'");

// O que a homologação manda exibir: cupom e quem paga, CPF/CNPJ da nota, observação de retirada, "customization" no singular.
$d = Ifood::detalhesDoPedido($pedidoIfood('x', [
    'benefits' => [['value' => 5.0, 'target' => 'CART', 'sponsorshipValues' => [['name' => 'IFOOD', 'value' => 3.0], ['name' => 'MERCHANT', 'value' => 2.0]]],
                   ['value' => 4.99, 'target' => 'DELIVERY_FEE', 'sponsorshipValues' => [['name' => 'EXTERNAL', 'value' => 4.99], ['name' => 'MERCHANT', 'value' => 0]]]],
    'customer' => ['documentNumber' => '12345678909', 'documentType' => 'CPF'],
]));
conferir('Cupons com quem paga (iFood, loja ou parceiro)', $d['cupons'], ['Cupom de R$ 5,00 (carrinho) · quem paga: iFood R$ 3,00, Loja R$ 2,00', 'Cupom de R$ 4,99 (taxa de entrega) · quem paga: parceiro do iFood R$ 4,99']);
conferir('CPF/CNPJ da nota fiscal', $d['documento'], 'CPF 12345678909');
conferir('Taxas adicionais (additionalFees) são lidas', Ifood::detalhesDoPedido($pedidoIfood('x', ['total' => ['additionalFees' => 1]]))['taxas_adicionais_centavos'], 100);
[$pRetirada] = Ifood::converter($pedidoIfood('y', ['orderType' => 'TAKEOUT', 'delivery' => null, 'takeout' => ['mode' => 'DEFAULT', 'observations' => 'Cliente espera no estacionamento']]));
conferir('Observação da retirada entra nas observações do pedido', str_contains($pRetirada['observacoes'], 'estacionamento'), true);
[, $itensCustom] = Ifood::converter($pedidoIfood('z', ['items' => [['name' => 'Pizza', 'quantity' => 1, 'unitPrice' => 30, 'totalPrice' => 33, 'options' => [['name' => 'Borda', 'quantity' => 1, 'customization' => [['name' => 'Catupiry']]]]]]]));
conferir('Complemento com a lista "customization" (singular) também é lido', str_contains($itensCustom[0]['observacoes'], 'Catupiry'), true);

echo "\nIFOOD: SIMULADOR\n";
Env::definir('IFOOD_CLIENT_ID', '');
$zerar();
$simulado = $ifood->simularPedido('DELIVERY');
$doSimulador = $pedidos->porId($simulado['id']);
conferir('Pedido de teste entra no Kanban como iFood, marcado como teste e já confirmado', [$doSimulador['origem'], $doSimulador['ifood']['simulado'], $doSimulador['ifood']['confirmado']], ['ifood', true, true]);
conferir('O simulador não chama o iFood', $chamadas, []);
$servico->mudarStatus($simulado['id'], 'em_preparo', null, $dono);
conferir('Etapas do pedido de teste também não chamam o iFood', $chamadas, []);
$retirada = $pedidos->porId($ifood->simularPedido('TAKEOUT')['id']);
conferir('Simular retirada', [$retirada['tipo'], $retirada['taxa_entrega_centavos']], ['retirada', 0]);

echo "\nIFOOD: CREDENCIAIS PELOS CAMPOS DA TELA (Client Secret cifrado)\n";
foreach (['IFOOD_CLIENT_ID', 'IFOOD_CLIENT_SECRET', 'IFOOD_TIPO_APP'] as $variavel) {
    Env::definir($variavel, '');
}
Env::definir('APP_KEY', str_repeat('k', 64));
$ifood->removerCredenciais();
$camposDoErro = static function (callable $acao): array {
    try {
        $acao();
        return [];
    } catch (App\Core\ErroHttp $e) {
        return array_keys($e->campos);
    }
};
conferir('Sem credenciais (ambiente e tela vazios): modo simulado', [$ifood->situacao()['modo'], $ifood->situacao()['credenciais']['origem']], ['simulado', 'nenhuma']);
conferir('Validação: Client ID curto e sem secret', $camposDoErro(fn () => $ifood->salvarCredenciais('abc', '', 'centralizado')), ['client_id', 'client_secret']);
conferir('Validação: secret com espaço e tipo inexistente', $camposDoErro(fn () => $ifood->salvarCredenciais('client-painel-123', 'tem espaco', 'outro')), ['client_secret', 'tipo_app']);
$s = $ifood->salvarCredenciais('client-painel-123', 'segredo-do-painel-xyz', 'centralizado');
conferir('Salvou: modo real, origem painel, secret salvo e tipo', [$s['modo'], $s['credenciais']['origem'], $s['credenciais']['client_id'], $s['credenciais']['secret_salvo'], $s['tipo_app']], ['real', 'painel', 'client-painel-123', true, 'centralizado']);
$noBanco = json_encode($config->todas());
conferir('O banco guarda o secret cifrado, nunca em texto', [str_contains($noBanco, 'segredo-do-painel-xyz'), str_contains($noBanco, '"ifood_client_secret":"v1:')], [false, true]);
conferir('A situação do painel não leva o secret', str_contains(json_encode($ifood->situacao()), 'segredo-do-painel-xyz'), false);
conferir('Duas cifragens do mesmo texto saem diferentes e abrem de volta', [App\Core\Segredo::cifrar('a') !== App\Core\Segredo::cifrar('a'), App\Core\Segredo::decifrar(App\Core\Segredo::cifrar('olá'))], [true, 'olá']);

// As credenciais da tela são as que vão na chamada ao iFood.
$respostas['#/oauth/token$#'] = fn () => $json(['accessToken' => 'tok-painel', 'expiresIn' => 21600]);
$respostas['#/merchant/v1.0/merchants$#'] = fn () => $json([['id' => 'loja-p', 'name' => 'Loja do painel']]);
$zerar();
$s = $ifood->conectar();
conferir('Centralizado com credenciais da tela: conecta e acha a loja', [$s['estado'], $s['loja']['id'] ?? null], ['conectado', 'loja-p']);
parse_str((string) $chamadas[0]['corpo'], $enviado);
conferir('A chamada de token leva o Client ID e o secret que foram digitados', [$enviado['grantType'] ?? null, $enviado['clientId'] ?? null, $enviado['clientSecret'] ?? null], ['client_credentials', 'client-painel-123', 'segredo-do-painel-xyz']);

// Secret em branco mantém o salvo e não desconecta; trocar qualquer credencial desconecta.
$s = $ifood->salvarCredenciais('client-painel-123', '', 'centralizado');
conferir('Salvar de novo com o secret em branco: mantém o salvo e continua conectado', [$s['credenciais']['secret_salvo'], $s['estado']], [true, 'conectado']);
$s = $ifood->salvarCredenciais('client-painel-123', '', 'distribuido');
conferir('Trocar o tipo do aplicativo desconecta a loja e esquece a loja antiga', [$s['estado'], $s['loja']], ['desconectado', null]);
$ifood->salvarCredenciais('client-painel-123', '', 'centralizado');
$ifood->conectar();
$s = $ifood->salvarCredenciais('outro-client-9999', 'novo-segredo-abc', 'centralizado');
conferir('Trocar o Client ID e o secret desconecta', [$s['estado'], $s['credenciais']['client_id']], ['desconectado', 'outro-client-9999']);
$s = $ifood->removerCredenciais();
conferir('Remover: volta ao modo simulado e apaga o secret', [$s['modo'], $s['credenciais']['secret_salvo'], str_contains(json_encode($config->todas()), 'v1:')], ['simulado', false, false]);

// As variáveis de ambiente valem primeiro e bloqueiam a edição pela tela.
Env::definir('IFOOD_CLIENT_ID', 'id-do-ambiente-1');
Env::definir('IFOOD_CLIENT_SECRET', 'secret-do-ambiente-1');
$s = $ifood->situacao();
conferir('Com as variáveis de ambiente: origem ambiente e tela só leitura', [$s['credenciais']['origem'], $s['credenciais']['editavel'], $s['credenciais']['client_id']], ['ambiente', false, 'id-do-ambiente-1']);
conferir('Salvar pela tela com credenciais no ambiente é recusado', codigoDoErro(fn () => $ifood->salvarCredenciais('client-painel-123', 'segredo-do-painel-xyz', 'centralizado')), '409 ifood_credenciais_no_ambiente');
conferir('Remover pela tela com credenciais no ambiente é recusado', codigoDoErro(fn () => $ifood->removerCredenciais()), '409 ifood_credenciais_no_ambiente');
Env::definir('IFOOD_CLIENT_ID', '');
Env::definir('IFOOD_CLIENT_SECRET', '');

// Sem APP_KEY não dá para proteger o secret: recusa em vez de guardar em texto.
Env::definir('APP_KEY', '');
conferir('Sem APP_KEY no servidor: não grava o secret', codigoDoErro(fn () => $ifood->salvarCredenciais('client-painel-123', 'segredo-do-painel-xyz', 'centralizado')), '409 ifood_sem_app_key');
// APP_KEY trocada: o secret antigo não abre mais e a tela avisa para digitar de novo.
Env::definir('APP_KEY', str_repeat('k', 64));
$ifood->salvarCredenciais('client-painel-123', 'segredo-do-painel-xyz', 'centralizado');
Env::definir('APP_KEY', str_repeat('z', 64));
$s = $ifood->situacao();
conferir('APP_KEY trocada: secret ilegível, modo simulado e aviso na tela', [$s['credenciais']['secret_ilegivel'], $s['modo']], [true, 'simulado']);
Env::definir('APP_KEY', str_repeat('k', 64));
$ifood->removerCredenciais();

echo "\nPLATAFORMAS (bloco comum dos apps de entrega)\n";
conferir('Pedido do iFood leva o bloco "plataforma" com o nome, o prazo e quem entrega; o bloco "ifood" é o mesmo', [
    $doSimulador['plataforma']['nome'], $doSimulador['plataforma']['prazo_confirmacao_min'], $doSimulador['plataforma']['entrega_da_plataforma'],
    $doSimulador['plataforma'] === $doSimulador['ifood'],
], ['iFood', Ifood::PRAZO_CONFIRMACAO_MIN, $doSimulador['ifood']['entregue_por'] === 'IFOOD', true]);
$doCardapio = $pedidos->porId($pedidoComum());
conferir('Pedido do cardápio não tem bloco de plataforma', [$doCardapio['plataforma'], $doCardapio['ifood'], App\Integrations\Plataformas::eDePlataforma($doCardapio)], [null, null, false]);
conferir('Condição SQL "fora dos apps" lista as origens dos apps', App\Integrations\Plataformas::sqlForaDosApps('p.origem'), "p.origem NOT IN ('ifood', '99food')");
$resumoApp = App\Services\EntregaService::resumo($doSimulador);
conferir('Resumo da entrega: pedido de app leva o nome do app (sem botão de WhatsApp)', [$resumoApp['app'], App\Services\EntregaService::resumo($doCardapio)['app']], ['iFood', null]);

echo "\nCOMANDA EM LINHAS (o que o agente imprime)\n";
$texto = static fn (array $linhas): string => implode("\n", array_map(static fn (array $l): string => $l['t'] . (isset($l['d']) ? ' | ' . $l['d'] : ''), $linhas));
$doIfood = $texto(Comanda::linhas($doSimulador, ['nome_loja' => 'Família Massas', 'com_preco' => false]));
conferir('Comanda do iFood: número do app e "pago online" mesmo sem preços', [str_contains($doIfood, 'iFood nº ' . $doSimulador['ifood']['display_id'] . ' (TESTE)'), str_contains($doIfood, 'PAGO ONLINE - NÃO COBRAR'), str_contains($doIfood, 'TOTAL')], [true, true, false]);
conferir('Comanda do iFood: cupom com quem paga (exigência da homologação) e sem CPF impresso', [str_contains($doIfood, 'quem paga: iFood R$ 3,00, Loja R$ 2,00'), str_contains($doIfood, '12345678909')], [true, false]);
$aCobrar = $doSimulador;
$aCobrar['plataforma']['pago_online'] = false;   // a comanda lê o bloco comum dos apps
$aCobrar['plataforma']['a_cobrar_centavos'] = 1234;
conferir('Comanda do iFood a cobrar: o valor é o de payments.pending, não o total', str_contains($texto(Comanda::linhas($aCobrar, ['nome_loja' => 'X', 'com_preco' => false])), 'COBRAR R$ 12,34'), true);
conferir('Comanda do iFood: código de coleta e quem entrega', [str_contains($doIfood, 'Código de coleta: '), str_contains($doIfood, 'Entregador do iFood')], [true, true]);
$comum = $pedidos->porId($pedidoComum());
$comPreco = $texto(Comanda::linhas($comum, ['nome_loja' => 'Família Massas', 'com_preco' => true]));
conferir('Comanda comum com preço: total e o pagamento num quadro em destaque (D97); com o telefone na entrega e na retirada (D139)', [str_contains($comPreco, 'TOTAL | R$ 24,90'), str_contains($comPreco, 'PAGAMENTO: PIX'), str_contains($comPreco, '(11) 91234-5678')], [true, true, true]);
$naMesa = $texto(Comanda::linhas(array_merge($comum, ['tipo' => 'local']), ['nome_loja' => 'Família Massas', 'com_preco' => true]));
conferir('Na mesa a comanda não leva telefone (só o nome de quem pediu, D139)', str_contains($naMesa, '91234-5678'), false);
$semPreco = Comanda::linhas($comum, ['nome_loja' => 'X', 'com_preco' => false]);
$quadroPagamento = array_values(array_filter($semPreco, static fn (array $l): bool => str_starts_with($l['t'], 'PAGAMENTO')));
conferir('Comanda sem preço por item: o pagamento sai no quadro e o TOTAL sai no resumo mesmo assim (D118)', [$quadroPagamento[0]['t'] ?? null, $quadroPagamento[0]['e'] ?? null, str_contains($texto($semPreco), 'TOTAL | R$ 24,90')], ['PAGAMENTO: PIX', 'caixa', true]);
$aConfirmar = $comum;
$aConfirmar['tipo'] = 'entrega';
$aConfirmar['taxa_entrega_centavos'] = 0;
$aConfirmar['observacoes'] = App\Services\PedidoService::TAXA_A_CONFIRMAR;
conferir('Entrega sem localização: o resumo mostra a taxa a confirmar antes do total (D118)', str_contains($texto(Comanda::linhas($aConfirmar, ['nome_loja' => 'X', 'com_preco' => false])), 'Taxa de entrega | a confirmar'), true);
conferir('Dinheiro com troco, pedido da mesa ("na mesa", D112) e salão pra viagem', [
    Comanda::pagamentoEmDestaque(['pagamento' => 'dinheiro', 'troco_para_centavos' => 10000]), Comanda::pagamentoEmDestaque(['pagamento' => 'caixa', 'tipo' => 'local', 'troco_para_centavos' => null]),
    Comanda::pagamentoEmDestaque(['pagamento' => 'dinheiro', 'troco_para_centavos' => null]), Comanda::pagamentoEmDestaque(['pagamento' => 'caixa', 'tipo' => 'viagem', 'troco_para_centavos' => null]),
], ['PAGAMENTO: DINHEIRO, TROCO PARA R$ 100,00', 'PAGAMENTO NA MESA', 'PAGAMENTO: DINHEIRO, SEM TROCO', 'PAGAMENTO NA CONTA']);

// D122: depois dos pratos, só a taxa, o total e o pagamento (saíram o "CLIENTE:", o telefone e o resumo dos itens).
$linhasTeste = Comanda::teste(['nome_loja' => 'X', 'com_preco' => true]);
$textos = array_column($linhasTeste, 't');
$posPagamento = array_key_first(array_filter($textos, static fn (string $t): bool => str_starts_with($t, 'PAGAMENTO')));
$posUltimoPrato = max(array_keys(array_filter($textos, static fn (string $t): bool => str_starts_with($t, 'Molho: '))));
$posTotal = array_search('TOTAL', $textos, true);
// D139: o telefone do cliente voltou, mas no alto (junto do nome), só na entrega e na retirada.
$posTelefone = array_search('(11) 91234-5678', $textos, true);
conferir('Telefone formatado logo depois do nome, antes do primeiro prato (D139)', [$posTelefone !== false && $posTelefone < array_search('1x Monte seu prato', $textos, true), $textos[$posTelefone - 1] ?? null], [true, 'Comanda de teste']);
conferir('Fim da comanda: taxa, TOTAL e pagamento, depois dos pratos; nada de resumo nem "CLIENTE:" (D122)', [
    $posTotal > $posUltimoPrato && $posTotal < $posPagamento, $textos[$posTotal - 1] ?? null, in_array('RESUMO DO PEDIDO', $textos, true),
    count(array_filter($textos, static fn (string $t): bool => str_starts_with($t, 'CLIENTE:'))), $textos[5] ?? null,
], [true, 'Taxa de entrega', false, 0, 'Comanda de teste']);
conferir('Com 2 ou mais pratos, cada um leva o número do pedido à direita, sem valor (D131)', array_column(array_filter($linhasTeste, static fn (array $l): bool => preg_match('/^\d+x /', $l['t']) === 1), 'd'), ['#0', '#0', '#0']);
conferir('O número vai num círculo (D131)', count(array_filter($linhasTeste, static fn (array $l): bool => ($l['o'] ?? false) === true)), 3);
conferir('Com um prato só, nada à direita do nome (D131)', array_column(array_filter(Comanda::linhas($comum, ['nome_loja' => 'X', 'com_preco' => true]), static fn (array $l): bool => preg_match('/^\d+x /', $l['t']) === 1), 'd'), []);
conferir('Comanda de teste tem acentos (o agente precisa imprimi-los)', str_contains($texto(Comanda::teste(['nome_loja' => 'X', 'com_preco' => true])), 'ação, pão'), true);

echo "\nCOMANDA COMO LISTA DE MARCAR (D95)\n";
$catalogoComanda = (new App\Repositories\CardapioRepository())->publico();
$idDe = static fn (string $lista, string $nome): int => array_column($catalogoComanda[$lista], 'id', 'nome')[$nome];
$montagemLista = [
    'tamanho' => ['id' => $idDe('tamanhos', 'Meio'), 'nome' => 'Meio'], 'massa' => ['id' => $idDe('massas', 'Nhoque'), 'nome' => 'Nhoque'],
    'molho' => ['id' => $idDe('molhos', 'Pesto'), 'nome' => 'Pesto'],
    'inclusos' => [['id' => $idDe('ingredientes', 'Milho'), 'nome' => 'Milho']], 'extras' => [['id' => $idDe('ingredientes', 'Carne seca'), 'nome' => 'Carne seca']],
];
$secoes = Comanda::checklist($montagemLista, $catalogoComanda);
$marcadas = static fn (array $secoes): array => array_map(static fn (array $s): array => [$s['titulo'], array_column(array_filter($s['opcoes'], static fn (array $o): bool => $o['marcada']), 'nome'), count($s['opcoes'])], $secoes);
conferir('Só o que foi escolhido (D112), na ordem do panfleto (molho por último); grupo sem escolha (Queijos) não sai', $marcadas($secoes), [
    ['Tamanho', ['Meio'], 1], ['Massa', ['Nhoque'], 1], ['Proteínas', ['Carne seca'], 1], ['Acompanhamentos', ['Milho'], 1], ['Molho', ['Pesto'], 1],
]);
$orfa = $montagemLista;
$orfa['massa'] = ['id' => 99999, 'nome' => 'Rondelli'];
$orfa['extras'] = [['id' => 88888, 'nome' => 'Trufa']];
$secoesOrfas = $marcadas(Comanda::checklist($orfa, $catalogoComanda));
conferir('O que o cliente pediu e saiu do cardápio continua na comanda, marcado (a cozinha nunca perde o pedido)', [$secoesOrfas[1][1], $secoesOrfas[1][2], end($secoesOrfas)[0], $secoesOrfas[count($secoesOrfas) - 2]], [['Rondelli'], 1, 'Molho', ['Outros', ['Trufa'], 1]]);
Banco::conexao()->exec("INSERT INTO ingredientes (nome, grupo, preco_extra_centavos, ordem) VALUES ('Orégano', 'Tempero (quanto quiser)', 0, 999)");
$comOregano = $montagemLista;
$comOregano['inclusos'][] = ['nome' => 'Orégano'];
$comTempero = array_column(Comanda::checklist($comOregano), 'titulo');
conferir('Os grupos saem na ordem do cadastro (D119): o grupo novo, por último no cadastro, vem antes do molho', array_slice($comTempero, -3), ['Acompanhamentos', 'Tempero (quanto quiser)', 'Molho']);
Banco::conexao()->exec("UPDATE ingredientes SET ordem = -1 WHERE nome = 'Orégano'");
conferir('Grupo movido para cima no cadastro sai antes na comanda (D119)', array_column(Comanda::checklist($comOregano), 'titulo')[2] ?? null, 'Tempero (quanto quiser)');
Banco::conexao()->exec("DELETE FROM ingredientes WHERE nome = 'Orégano'");
// Mesmo nome em dois grupos (Carne seca em Proteínas e em Recheios): a escolha sai só no grupo do id dela, uma vez.
Banco::conexao()->exec("INSERT INTO ingredientes (nome, grupo, preco_extra_centavos, ordem) VALUES ('Carne seca', 'Recheios', 0, 998)");
$duplicado = array_values(array_filter($marcadas(Comanda::checklist($montagemLista)), static fn (array $s): bool => in_array('Carne seca', $s[1], true)));
conferir('Ingrediente com o mesmo nome em outro grupo não se repete na comanda (Proteínas e Recheios)', array_column($duplicado, 0), ['Proteínas']);
Banco::conexao()->exec("DELETE FROM ingredientes WHERE nome = 'Carne seca' AND grupo = 'Recheios'");
$linhasLista =Comanda::linhas(['id' => 7, 'tipo' => 'retirada', 'mesa' => null, 'origem' => 'cardapio', 'criado_em' => '2026-11-20T12:00:00Z', 'cliente_nome' => 'Ana', 'cliente_telefone' => '',
    'observacoes' => '', 'taxa_entrega_centavos' => 0, 'total_centavos' => 0, 'pagamento' => 'pix', 'troco_para_centavos' => null,
    'itens' => [['nome' => 'Monte seu prato', 'quantidade' => 2, 'preco_unit_centavos' => 0, 'observacoes' => '', 'montagem' => $montagemLista]]], ['nome_loja' => 'X', 'com_preco' => false]);
$textoLista = $texto($linhasLista);
conferir('Prato na comanda: uma linha por seção, só o escolhido (D112); nada da lista inteira', [
    str_contains($textoLista, '2x Monte seu prato'), str_contains($textoLista, 'Massa: Nhoque'), str_contains($textoLista, 'Proteínas: Carne seca'),
    str_contains($textoLista, 'Molho: Pesto'), str_contains($textoLista, 'Penne'), str_contains($textoLista, 'Queijos'), str_contains($textoLista, '□'),
], [true, true, true, true, false, false, false]);
$posLista = array_search('- Bacon', $textos, true);
conferir('Mais de uma escolha no grupo sai em lista, um por linha, sem vírgula (D115)', [$posLista !== false, str_ends_with((string) $textos[array_key_last(array_filter(array_slice($textos, 0, (int) $posLista, true), static fn (string $t): bool => !str_starts_with($t, '- ')))], ':'), count(array_filter($textos, static fn (string $t): bool => str_contains($t, 'Bacon,')))], [true, true, 0]);
$estilos = array_column($linhasTeste, 'e');
$posPrimeiro = array_search('1x Monte seu prato', $textos, true);
$posSegundo = array_search('1x Lasanha da casa', $textos, true);
conferir('Um traço separa um prato do outro (D112) e cada prato abre com a modalidade (D139)', [$posSegundo > $posPrimeiro, $estilos[$posSegundo - 2], $textos[$posSegundo - 1], $textos[$posPrimeiro - 1]], [true, 'linha', 'ENTREGA', 'ENTREGA']);

echo "\nAGENTE DE IMPRESSÃO\n";
$agente = new AgenteImpressao();
$antes = $pedidoComum();   // pedido de antes do agente existir: não pode sair impresso de repente
conferir('Sem código, ninguém entra', $agente->codigoValido('qualquer'), false);
$pdo->exec("UPDATE pedidos SET criado_em = '2026-01-01 00:00:00'");
$codigo = $agente->gerarCodigo();
conferir('O código gerado vale e liga o modo agente', [$agente->codigoValido($codigo), $agente->ajustes()['modo']], [true, 'agente']);
conferir('Outro código não vale', $agente->codigoValido($codigo . 'x'), false);
conferir('O banco guarda só o hash do código', str_contains(json_encode($config->todas()), $codigo), false);
conferir('Agente que nunca se conectou: faixa no painel', $agente->alertaParaOPainel()['estado'] ?? null, 'offline');

$info = ['computador' => 'CAIXA', 'versao' => 1, 'pronta' => true, 'impressoras' => [['nome' => 'QIA-8388', 'status' => 'Normal', 'padrao' => false], ['nome' => 'Microsoft Print to PDF', 'status' => 'Normal', 'padrao' => true]]];
$depois = $pedidoComum();
$doIfoodNovo = $ifood->simularPedido('DELIVERY')['id'];
$ciclo = $agente->ciclo($info);
$idsDoCiclo = array_column($ciclo['trabalhos'], 'pedido_id');
conferir('O agente recebe as comandas dos pedidos novos (cardápio e iFood)', $idsDoCiclo, [$depois, $doIfoodNovo]);
conferir('Pedido de antes de instalar o agente não sai', in_array($antes, $idsDoCiclo, true), false);
conferir('Cada comanda vem pronta em linhas', $ciclo['trabalhos'][0]['linhas'][1], ['t' => '#' . $depois, 'e' => 'numero', 'a' => 'c']);
conferir('Os ajustes vão junto (impressora, jeito de enviar, papel, letra, vias)', array_keys($ciclo['ajustes']), ['impressora', 'linguagem', 'largura_mm', 'altura_mm', 'margem_mm', 'fonte', 'vias']);
conferir('Padrão: cupom ESC/POS direto (não depende do driver do Windows)', $ciclo['ajustes']['linguagem'], 'escpos');
conferir('Pedido entregue ao agente fica marcado como impresso por ele', $pedidos->porId($depois)['impresso_por'], 'agente');
conferir('O ciclo seguinte não entrega a mesma comanda de novo', $agente->ciclo($info)['trabalhos'], []);
conferir('Agente conectado: sem faixa', $agente->alertaParaOPainel(), null);

foreach ($ciclo['trabalhos'] as $t) {
    $agente->resultado($t['id'], true, null);
}
conferir('Impressa: o trabalho fica "feito"', array_column($agente->situacao()['trabalhos'], 'estado', 'pedido_id')[$depois], 'feito');

// Navegador e agente ao mesmo tempo: quem pegar primeiro imprime, o outro não.
$disputado = $pedidoComum();
$pedidos->reivindicarImpressao($disputado, 'estacao-do-navegador');
conferir('Pedido que o navegador já pegou não sai de novo no agente', array_column($agente->ciclo($info)['trabalhos'], 'pedido_id'), []);

// Falha: volta para a fila até 3 vezes, depois a faixa do painel avisa.
$falha = $pedidoComum();
$t = $agente->ciclo($info)['trabalhos'][0];
$agente->resultado($t['id'], false, 'Sem papel');
$t2 = $agente->ciclo($info)['trabalhos'][0] ?? null;
conferir('Falhou: a comanda volta e sai no ciclo seguinte', $t2['id'] ?? null, $t['id']);
$agente->resultado($t['id'], false, 'Sem papel');
$agente->ciclo($info);
$agente->resultado($t['id'], false, 'Sem papel');
conferir('Três falhas: desiste e a faixa do painel diz qual pedido', [$agente->alertaParaOPainel()['estado'] ?? null, $agente->alertaParaOPainel()['pedidos'] ?? null], ['falhas', [$falha]]);
$agente->pedirReimpressao($falha);
$reimpressao = $agente->ciclo($info)['trabalhos'][0];
conferir('"Reimprimir" no modo agente vai para a fila do agente (e tira a faixa)', [$reimpressao['tipo'], $reimpressao['pedido_id'], $agente->alertaParaOPainel()], ['reimpressao', $falha, null]);
conferir('A reimpressão sai marcada como reimpressão', str_contains($texto($reimpressao['linhas']), 'REIMPRESSÃO'), true);
$agente->resultado($reimpressao['id'], true, null);

// Impressora pausada no Windows: as comandas esperam (sem gastar tentativas) e o painel avisa.
$config->salvar(['impressora_nome' => 'QIA-8388']);
$pausada = $info;
$pausada['pronta'] = false;
$pausada['impressoras'][0]['status'] = 'Paused';
$esperando = $pedidoComum();
conferir('Impressora pausada: nenhuma comanda entregue', $agente->ciclo($pausada)['trabalhos'], []);
conferir('Impressora pausada: faixa no painel com o motivo', $agente->alertaParaOPainel()['texto'] ?? null, 'A impressora "QIA-8388" está pausada no Windows. As comandas ficam na fila até ela voltar.');
conferir('Quando ela volta, a comanda que esperava sai', array_column($agente->ciclo($info)['trabalhos'], 'pedido_id'), [$esperando]);
$config->salvar(['impressora_nome' => 'Impressora que não existe']);
conferir('Impressora escolhida que sumiu do computador: faixa no painel', $agente->alertaParaOPainel()['estado'] ?? null, 'impressora');
$config->salvar(['impressora_nome' => 'QIA-8388']);

// O que sai sozinho: dá para desligar uma origem.
$agente->salvarAjustes(['modo' => 'agente', 'impressora' => 'QIA-8388', 'linguagem' => 'driver', 'largura_mm' => 100, 'altura_mm' => 150, 'margem_mm' => 3, 'fonte' => 'm', 'vias' => 1, 'com_preco' => false, 'origens' => ['cardapio', 'whatsapp', 'balcao']]);
$semIfood = $ifood->simularPedido('DELIVERY')['id'];
conferir('Origem iFood desligada: o pedido do iFood não sai sozinho', in_array($semIfood, array_column($agente->ciclo($info)['trabalhos'], 'pedido_id'), true), false);
conferir('Parametrização gravada (etiqueta 100 × 150 pelo driver)', array_intersect_key($agente->ajustes(), array_flip(['linguagem', 'largura_mm', 'altura_mm', 'origens'])), ['linguagem' => 'driver', 'largura_mm' => 100, 'altura_mm' => 150, 'origens' => ['cardapio', 'whatsapp', 'balcao']]);
conferir('Validação: largura que não existe e altura fora da faixa', array_keys($agente->salvarAjustes(['modo' => 'agente', 'linguagem' => 'zpl', 'largura_mm' => 90, 'altura_mm' => 10, 'margem_mm' => 3, 'fonte' => 'm', 'vias' => 1, 'origens' => []])), ['linguagem', 'largura_mm', 'altura_mm']);
$agente->pedirTeste();
$teste = $agente->ciclo($info)['trabalhos'][0];
conferir('Comanda de teste pelo agente', [$teste['tipo'], $teste['pedido_id'], $teste['linhas'][1]['t']], ['teste', null, 'TESTE']);

// Modo navegador: o agente continua conectado, mas não imprime nada sozinho.
$agente->salvarAjustes(['modo' => 'navegador', 'largura_mm' => 80, 'altura_mm' => 0, 'margem_mm' => 3, 'fonte' => 'm', 'vias' => 1, 'origens' => AgenteImpressao::ORIGENS]);
$pedidoComum();
conferir('Modo navegador: o agente não pega pedido nenhum e não há faixa', [$agente->ciclo($info)['trabalhos'], $agente->alertaParaOPainel()], [[], null]);
$agente->revogar();
conferir('Desligar o agente: o código para de valer', $agente->codigoValido($codigo), false);

echo "\nPASSO A PASSO DA IMPRESSORA (D86)\n";
$codigo = $agente->gerarCodigo();
$virtuais = ['nome' => 'Microsoft Print to PDF', 'status' => 'Normal', 'padrao' => true, 'porta' => 'PORTPROMPT:', 'driver' => 'Microsoft Print To PDF'];
$agente->ciclo(['computador' => 'CAIXA', 'versao' => 3, 'pronta' => true, 'impressoras' => [
    ['nome' => 'QIA-8388', 'status' => 'Normal', 'padrao' => false, 'porta' => 'USB001', 'driver' => 'LABEL'], $virtuais,
    ['nome' => 'OneNote (Desktop)', 'status' => 'Normal', 'padrao' => false, 'porta' => 'nul:', 'driver' => 'Send to Microsoft OneNote 16 Driver'],
]]);
$lista = $agente->situacao()['agente']['impressoras'];
conferir('PDF e OneNote ficam marcadas como virtuais; a térmica USB não', array_column($lista, 'virtual', 'nome'), ['QIA-8388' => false, 'Microsoft Print to PDF' => true, 'OneNote (Desktop)' => true]);
conferir('Agente antigo (sem porta): reconhece pelo nome', [AgenteImpressao::virtual(['nome' => 'Microsoft XPS Document Writer']), AgenteImpressao::virtual(['nome' => 'Elgin i9'])], [true, false]);
$base = ['modo' => 'agente', 'impressora' => 'QIA-8388', 'linguagem' => 'escpos', 'largura_mm' => 58, 'altura_mm' => 0, 'margem_mm' => 3, 'fonte' => 'm', 'vias' => 1, 'com_preco' => false, 'origens' => AgenteImpressao::ORIGENS];
$agente->salvarAjustes($base);
conferir('Antes do teste, nada confirmado', $agente->situacao()['agente']['confirmada_em'], null);
$agente->confirmar();
conferir('"Saiu certinha": fica confirmado', $agente->situacao()['agente']['confirmada_em'] !== null, true);
$agente->salvarAjustes(['vias' => 2] + $base);
conferir('Mudar vias não desfaz a confirmação', $agente->situacao()['agente']['confirmada_em'] !== null, true);
$agente->salvarAjustes(['linguagem' => 'tspl'] + $base);
conferir('Trocar o jeito de enviar pede um teste novo', $agente->situacao()['agente']['confirmada_em'], null);
$agente->confirmar();
$agente->salvarAjustes(['largura_mm' => 80] + $base);
conferir('Trocar a largura pede um teste novo', $agente->situacao()['agente']['confirmada_em'], null);
$agente->confirmar();
$novo = $agente->gerarCodigo();
$s = $agente->situacao();
conferir('Baixar o programa de novo: confirmação e sinal do antigo zerados (a tela espera o novo ligar)', [$s['agente']['confirmada_em'], $s['agente']['online'], $agente->codigoValido($codigo), $agente->codigoValido($novo)], [null, false, false, true]);

$cmd = Instalador::cmd('https://loja.exemplo.com', $novo, "# agente\r\nWrite-Host 'oi'\r\n");
$marca = strrpos($cmd, Instalador::MARCADOR . "\r\n");
conferir('Instalador: só ASCII e quebra de linha CRLF (o cmd lê assim)', [preg_match('/[^\x00-\x7F]/', $cmd), preg_match("/(?<!\r)\n/", $cmd)], [0, 0]);
conferir('Instalador: já vem com o endereço e o código (nada para digitar)', [str_contains($cmd, "\$servidor = 'https://loja.exemplo.com'"), str_contains($cmd, "\$codigo = '{$novo}'")], [true, true]);
preg_match('/WriteAllBytes\(\$script, \[Convert\]::FromBase64String\(\'([^\']+)\'\)/', $cmd, $b64);
conferir('Instalador: o agente vai inteiro dentro dele', base64_decode($b64[1] ?? ''), "# agente\r\nWrite-Host 'oi'\r\n");
conferir('Instalador: o cmd para antes do PowerShell e o PowerShell começa no marcador', [$marca !== false, strpos($cmd, 'exit /b 1') < $marca, substr_count($cmd, Instalador::MARCADOR)], [true, true, 1]);
conferir('Instalador: abre sozinho com o Windows, escondido', [str_contains($cmd, "GetFolderPath('Startup')"), str_contains($cmd, '-WindowStyle Hidden')], [true, true]);
conferir('Instalador: aspas simples no endereço não quebram o script', str_contains(Instalador::cmd("https://x.com/a'b", 'c', 'x'), "'https://x.com/a''b'"), true);
conferir('Instalador de verdade: leva o agente.ps1 do repositório', str_contains(Instalador::cmd('https://x', 'c'), base64_encode((string) file_get_contents(dirname(__DIR__) . '/impressora/agente.ps1'))), true);
preg_match('/WriteAllBytes\(\$zip, \[Convert\]::FromBase64String\(\'([^\']+)\'\)/', $cmd, $zipDriver);
$arquivoZip = tempnam(sys_get_temp_dir(), 'drv');
file_put_contents($arquivoZip, base64_decode($zipDriver[1] ?? ''));
$listaZip = [];
$zipAberto = new ZipArchive();
if ($zipAberto->open($arquivoZip) === true) {
    for ($i = 0; $i < $zipAberto->numFiles; $i++) {
        $listaZip[] = $zipAberto->getNameIndex($i);
    }
    $zipAberto->close();
}
@unlink($arquivoZip);
sort($listaZip);
conferir('Instalador (D90): leva o driver da QIA-8388 (inf, catálogo assinado e DLLs) e cria a fila só quando nenhuma impressora usa USB', [
    $listaZip, str_contains($cmd, "Add-Printer -Name 'QIA-8388' -DriverName 'LABEL'"), str_contains($cmd, '-Verb RunAs'),
], [['LABELCORE.DLL', 'LABELUI.DLL', 'LabelPrinter.GPD', 'LabelPrinter.INI', 'labelprinter.inf', 'printer.cat'], true, true]);
$agente->revogar();

// ---------- 99Food: cliente da API e webhook (Etapa 3, D169) ----------
echo "\n99FOOD: CLIENTE DA API\n";
$chamadas99 = [];
$respostas99 = [];
$transporte99 = static function (string $metodo, string $url, array $cabecalhos, ?string $corpo) use (&$chamadas99, &$respostas99): array {
    $caminho = (string) parse_url($url, PHP_URL_PATH);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $consulta);
    $chamadas99[] = ['metodo' => $metodo, 'caminho' => $caminho, 'consulta' => $consulta, 'corpo' => $corpo, 'cabecalhos' => $cabecalhos];
    foreach ($respostas99 as $padrao => $resposta) {
        if (preg_match($padrao, $caminho) === 1) {
            return $resposta($corpo);
        }
    }
    return ['status' => 200, 'corpo' => '{"errno":0,"errmsg":"ok","requestId":"req-padrao","time":1,"data":true}', 'erro' => null];
};
$resposta99 = static fn (int $errno, mixed $dados = null, string $msg = 'ok'): array => ['status' => 200, 'corpo' => (string) json_encode(['errno' => $errno, 'errmsg' => $msg, 'requestId' => 'req-' . $errno, 'time' => 1, 'data' => $dados]), 'erro' => null];
Food99Api::trocarTransportePadrao($transporte99);
$api99 = new Food99Api($transporte99);
$food99 = new Food99($api99);
$cfg99 = new ConfigRepository();
$liberarLimites99 = static function () use ($cfg99): void {
    $cfg99->salvar(['food99_chamou_token' => '0', 'food99_chamou_renovar_token' => '0', 'food99_chamou_status_loja' => '0', 'food99_chamou_desligar' => '0', 'food99_token_espera_ate' => '0']);
};

conferir('Assinatura das chamadas: tira vazios, ordena pela tabela ASCII e põe o secret no fim (exemplo da documentação)',
    Food99Api::textoDaAssinatura(['app_id' => 12345, 'page_size' => 30, 'page_no' => 1, 'timestamp' => 1623814795, 'vazio' => ''], '87b69bab1a1548c1516189a5fb75e705'),
    'app_id=12345&page_no=1&page_size=30&timestamp=162381479587b69bab1a1548c1516189a5fb75e705');
conferir('Assinatura: lista vira "Array" (como no PHP da 99Food) e o sign é o md5 do texto', [
    Food99Api::textoDaAssinatura(['shop_infos' => [1, 2], 'b' => 'x'], 'S'), Food99Api::assinar(['a' => '1'], 'S'),
], ['b=x&shop_infos=ArrayS', md5('a=1S')]);
conferir('Webhook: didi-header-sign = md5(corpo cru . secret); maiúscula aceita; errado, vazio ou sem secret recusa', [
    Food99Api::assinaturaValida('12', '202cb962ac59075b964b07152d234b70', '3'),
    Food99Api::assinaturaValida('12', '202CB962AC59075B964B07152D234B70', '3'),
    Food99Api::assinaturaValida('12 ', '202cb962ac59075b964b07152d234b70', '3'),
    Food99Api::assinaturaValida('12', '', '3'),
    Food99Api::assinaturaValida('', md5(''), ''),
], [true, true, false, false, false]);
$exemplo99 = (string) file_get_contents(__DIR__ . '/fixtures/99food/orderNew.json');
$lido99 = Food99Api::lerJson($exemplo99);
conferir('JSON: ids de 64 bits sem perder dígitos (o exemplo da documentação e um acima do inteiro do PHP)', [
    (string) $lido99['data']['order_info']['order_id'], (string) $lido99['app_id'],
    Food99Api::lerJson('{"order_id":18446744073709551615}')['order_id'], $lido99['data']['order_info']['receive_address']['poi_lat'],
], ['1152921547153933576', '5764607584567296012', '18446744073709551615', -19.9440597]);

// Credenciais: ambiente primeiro; depois a tela (secret cifrado); sem nada, nenhuma.
Env::definir('FOOD99_APP_ID', '');
Env::definir('FOOD99_APP_SECRET', '');
conferir('Sem credenciais: não configurada e o token nem é pedido', [Food99Api::credenciais()['origem'], Food99Api::configurada(), $food99->token(), count($chamadas99)], ['nenhuma', false, null, 0]);
$cfg99->salvar(['food99_app_id' => '9999', 'food99_app_secret' => App\Core\Segredo::cifrar('segredo-do-painel-99')]);
conferir('Credenciais da tela: o secret é decifrado', [Food99Api::credenciais()['origem'], Food99Api::credenciais()['secret']], ['painel', 'segredo-do-painel-99']);
Env::definir('FOOD99_APP_ID', '1152921557674426642');
Env::definir('FOOD99_APP_SECRET', 'segredo-99-que-nao-pode-vazar');
conferir('Credenciais do ambiente valem primeiro', [Food99Api::credenciais()['origem'], Food99Api::credenciais()['id']], ['ambiente', '1152921557674426642']);

// Token da loja: só com uma loja ligada (o app_shop_id vem da 99Food quando a loja autoriza, D173).
$loja99 = 'loja-teste-1';
$chamadas99 = [];
conferir('Sem loja ligada: o token nem é pedido', [$food99->token(), count($chamadas99)], [null, 0]);
$food99->conexao();
App\Core\Banco::conexao()->prepare('UPDATE food99_conexao SET app_shop_id = ? WHERE id = 1')->execute([$loja99]);
$expira99 = time() + 7200;
$respostas99 = ['#/authtoken/get$#' => static fn (): array => $resposta99(0, ['app_id' => 1152921557674426642, 'app_shop_id' => $loja99, 'auth_token' => 'TOKEN-LOJA-1', 'token_expiration_time' => $expira99])];
$chamadas99 = [];
$liberarLimites99();
$t1 = $food99->token();
$t2 = $food99->token();
$c99 = $food99->conexao();
conferir('Token: GET com app_id, app_secret e app_shop_id na URL; guardado com a validade; a segunda vez não chama a 99Food', [
    $t1, $t2, count($chamadas99), $chamadas99[0]['metodo'] . ' ' . $chamadas99[0]['caminho'], $chamadas99[0]['consulta'],
    $c99['estado'], $c99['token_expira_em'], $c99['app_shop_id'],
], ['TOKEN-LOJA-1', 'TOKEN-LOJA-1', 1, 'GET /v1/auth/authtoken/get',
    ['app_id' => '1152921557674426642', 'app_secret' => 'segredo-99-que-nao-pode-vazar', 'app_shop_id' => $loja99],
    'conectado', gmdate('Y-m-d H:i:s', $expira99), $loja99]);

// Vencido: o get responde 10102 → renova; o get seguinte só depois de 30 s (limite), e aí vem o token novo.
$food99->tokenRecusado();
$respostas99 = [
    '#/authtoken/get$#' => static fn (): array => $resposta99(10102, null, 'auth_token expired'),
    '#/authtoken/refresh$#' => static fn (): array => $resposta99(0, true),
];
$chamadas99 = [];
$liberarLimites99();
$t3 = $food99->token();
$t4 = $food99->token();
conferir('Token vencido (10102): pede a renovação e não chama o get de novo antes de 30 s', [
    $t3, $t4, array_map(static fn (array $c): string => $c['caminho'], $chamadas99),
], [null, null, ['/v1/auth/authtoken/get', '/v1/auth/authtoken/refresh']]);
$respostas99 = ['#/authtoken/get$#' => static fn (): array => $resposta99(0, ['auth_token' => 'TOKEN-LOJA-2', 'token_expiration_time' => $expira99])];
$cfg99->salvar(['food99_chamou_token' => (string) (time() - 31)]);
conferir('30 s depois o get traz o token novo', $food99->token(), 'TOKEN-LOJA-2');

$food99->tokenRecusado();
$respostas99 = ['#/authtoken/get$#' => static fn (): array => $resposta99(14106, null, 'app_secret is wrong')];
$chamadas99 = [];
$liberarLimites99();
$t5 = $food99->token();
$c99 = $food99->conexao();
$t6 = $food99->token();
conferir('Secret errado (14106): erro legível, sem o secret; estado "erro"; espera 2 minutos para tentar de novo', [
    $t5, $c99['estado'], str_contains((string) $c99['ultimo_erro'], 'App Secret'), str_contains((string) $c99['ultimo_erro'], 'req-14106'),
    str_contains((string) $c99['ultimo_erro'], 'segredo-99'), $t6, count($chamadas99),
], [null, 'erro', true, true, false, null, 1]);
$noBanco99 = json_encode([$food99->conexao(), $cfg99->todas()]);
conferir('O secret do ambiente não fica no banco', str_contains((string) $noBanco99, 'segredo-99-que-nao-pode-vazar'), false);

// Ações do pedido.
$respostas99 = [];
$chamadas99 = [];
$r99 = $api99->confirmar('TOKEN-LOJA-2', '5764607801871631353');
conferir('Confirmar: POST JSON com o order_id como número (64 bits inteiro) e o requestId guardado', [
    $r99['ok'], $r99['request_id'], $chamadas99[0]['caminho'], $chamadas99[0]['corpo'], in_array('Content-Type: application/json', $chamadas99[0]['cabecalhos'], true),
], [true, 'req-padrao', '/v1/order/order/confirm', '{"auth_token":"TOKEN-LOJA-2","order_id":5764607801871631353}', true]);
$chamadas99 = [];
$api99->pronto('T', '1');
$api99->entregue('T', '2');
$api99->cancelar('T', '3', 1030);
$api99->cancelar('T', '4', 1080, 'Cliente ligou desistindo');
$api99->saiuParaEntrega('T', '5', ['nome' => 'Carlos  da Silva', 'telefone' => '(11) 98888-7777'], 1737900000, 1737903600);
conferir('Pronto, entregue, cancelar e saiu: caminhos e corpos', array_map(static fn (array $c): string => $c['caminho'] . ' ' . $c['corpo'], $chamadas99), [
    '/v1/order/order/ready {"auth_token":"T","order_id":1}',
    '/v1/order/order/delivered {"auth_token":"T","order_id":2}',
    '/v1/order/order/cancel {"auth_token":"T","order_id":3,"reason_id":1030}',
    '/v1/order/order/cancel {"auth_token":"T","order_id":4,"reason_id":1080,"reason":"Cliente ligou desistindo"}',
    '/v1/order/selfdelivery/dispatch {"auth_token":"T","order_id":5,"courier_info":{"courier_name":"Carlos da Silva","courier_first_name":"Carlos","courier_last_name":"da Silva","courier_phone_code":"+55","courier_phone":"11988887777"},"limit_time":{"pickup_time":1737900000,"delivery_time":1737903600}}',
]);
$chamadas99 = [];
$recusas99 = [
    $api99->confirmar('T', '12abc')['erro'], $api99->cancelar('T', '1', 9999)['ok'], $api99->cancelar('T', '1', 1080, '  ')['erro'],
    $api99->saiuParaEntrega('T', '1', ['nome' => '', 'telefone' => '1'], 1, 2)['ok'],
];
conferir('Recusado antes de chamar: id que não é número, motivo fora da lista, "Outro motivo" sem texto e entregador sem nome', [$recusas99, count($chamadas99)], [
    ['Número de pedido da 99Food inválido.', false, 'Para "Outro motivo", escreva o motivo do cancelamento.', false], 0,
]);
$respostas99 = ['#/order/confirm$#' => static fn (): array => $resposta99(10002, null, 'order_id invalid')];
$r99 = $api99->confirmar('T', '7');
conferir('errno diferente de 0 com HTTP 200 é falha, com a mensagem e o requestId', [$r99['ok'], $r99['errno'], $r99['erro'], $r99['request_id']], [false, 10002, 'A 99Food recusou os dados enviados (10002): order_id invalid', 'req-10002']);
$respostas99 = ['#/order/ready$#' => static fn (): array => ['status' => 502, 'corpo' => '<html>Bad gateway</html>', 'erro' => null]];
$r99 = $api99->pronto('T', '7');
$respostas99 = ['#/order/ready$#' => static fn (): array => ['status' => 0, 'corpo' => '', 'erro' => 'Could not resolve host: openapi.99food.com']];
$r99b = $api99->pronto('T', '7');
conferir('HTML de erro e queda de rede viram falha legível', [$r99['ok'], $r99['erro'], $r99b['ok'], $r99b['erro']], [
    false, 'A 99Food está com instabilidade (502). Tenta de novo sozinho.', false, 'Sem conexão com a 99Food: Could not resolve host: openapi.99food.com',
]);
$respostas99 = [];
$chamadas99 = [];
$inicio99 = microtime(true);
for ($i = 0; $i < 3; $i++) {
    $api99->pronto('T', (string) $i);
}
conferir('Limite de 5 por segundo: 3 "pronto" seguidos levam pelo menos 400 ms', microtime(true) - $inicio99 >= 0.39, true);
$liberarLimites99();
$chamadas99 = [];
$s1 = $api99->statusDaLoja('T', ['store_status' => 3, 'pause_time' => 1, 'pause_reason_code' => 1002]);
$s2 = $api99->statusDaLoja('T', ['store_status' => 1]);
conferir('Status da loja: no máximo 1 por minuto (a segunda nem sai)', [$s1['ok'], $s2['ok'], $s2['limitado'], count($chamadas99), $chamadas99[0]['corpo']], [
    true, false, true, 1, '{"auth_token":"T","store_status":3,"pause_time":1,"pause_reason_code":1002}',
]);

echo "\n99FOOD: WEBHOOK\n";
$segredo99 = 'segredo-99-que-nao-pode-vazar';
$eventos99 = static fn (): array => App\Core\Banco::conexao()->query('SELECT id, tipo, food99_pedido, processado_em, resultado FROM food99_eventos ORDER BY recebido_em, id')->fetchAll();
$w = $food99->receberWebhook($exemplo99, md5($exemplo99 . 'outro-secret'));
conferir('Assinatura errada: 401 e nada gravado', [$w['status'], $w['corpo']['errno'], count($eventos99())], [401, 401, 0]);
$w = $food99->receberWebhook($exemplo99, '');
conferir('Sem assinatura: 401 e nada gravado', [$w['status'], count($eventos99())], [401, 0]);
$w = $food99->receberWebhook($exemplo99, md5($exemplo99 . $segredo99));
$lista99 = $eventos99();
conferir('orderNew assinado: 200 {"errno":0,"errmsg":"ok"}, gravado com o pedido de 64 bits e esperando a Etapa 4', [
    $w['status'], $w['corpo'], $w['repetido'], count($lista99), $lista99[0]['id'], $lista99[0]['tipo'], $lista99[0]['food99_pedido'], $lista99[0]['processado_em'],
], [200, ['errno' => 0, 'errmsg' => 'ok'], false, 1, hash('sha256', $exemplo99), 'orderNew', '1152921547153933576', null]);
conferir('O último webhook fica registrado na conexão', $food99->conexao()['ultimo_webhook_em'] !== null, true);
$w = $food99->receberWebhook($exemplo99, md5($exemplo99 . $segredo99));
conferir('O mesmo corpo de novo (reenvio): 200 errno 0, marcado repetido, sem segunda linha', [$w['status'], $w['corpo']['errno'], $w['repetido'], count($eventos99())], [200, 0, true, 1]);
$cancel99 = '{"app_id":123,"app_shop_id":"xxx","type":"orderCancel","timestamp":1592970557,"data":{"order_id":5764607801871630353}}';
$loja99 = '{"app_id":123,"app_shop_id":"xxx","type":"shopStatus","timestamp":1592970557,"data":{"biz_status":1}}';
$imagem99 = '{"app_id":5764607549658103825,"type":"imageAuditStatus","timestamp":1608191929,"data":[{"head_img":"x","app_item_id_list":["023504_item"]}]}';
$quebrado99 = 'isto não é json';
foreach ([$cancel99, $loja99, $imagem99, $quebrado99] as $corpo99) {
    $food99->receberWebhook($corpo99, md5($corpo99 . $segredo99));
}
$porTipo99 = [];
foreach ($eventos99() as $e) {
    $porTipo99[$e['tipo']] = $e['food99_pedido'];
}
ksort($porTipo99);
conferir('Outros tipos (cancelamento, loja, lista em "data" e corpo que não é JSON) são gravados e respondidos com errno 0', $porTipo99, [
    'desconhecido' => '', 'imageAuditStatus' => '', 'orderCancel' => '5764607801871630353', 'orderNew' => '1152921547153933576', 'shopStatus' => '',
]);
Env::definir('FOOD99_APP_SECRET', '');
$cfg99->salvar(['food99_app_secret' => '']);
$w = $food99->receberWebhook($cancel99 . ' ', md5($cancel99 . ' '));
conferir('Sem App Secret configurado: todo webhook é recusado (401), mesmo com o md5 só do corpo', [$w['status'], count($eventos99())], [401, 5]);
$rotas99 = (string) file_get_contents(dirname(__DIR__) . '/config/routes.php');
conferir('A rota POST /webhook/99food existe', str_contains($rotas99, "\$r->post('/webhook/99food'"), true);
// ---------- 99Food: pedido no Kanban e o Kanban respondendo (Etapa 4, D170) ----------
echo "\n99FOOD: EVENTOS VIRAM PEDIDO\n";
Env::definir('FOOD99_APP_SECRET', $segredo99);
$liberarLimites99();
$respostas99 = ['#/authtoken/get$#' => static fn (): array => $resposta99(0, ['auth_token' => 'TOKEN-ETAPA4', 'token_expiration_time' => time() + 7200])];
$chamadas99 = [];
$caminhos99 = static function () use (&$chamadas99): array {
    return array_map(static fn (array $c): string => $c['caminho'], $chamadas99);
};
[$feitos99, $novos99] = $food99->processarEventos(20);
$resultados99 = [];
foreach (App\Core\Banco::conexao()->query('SELECT tipo, resultado, processado_em FROM food99_eventos ORDER BY recebido_em, id')->fetchAll() as $e) {
    $resultados99[$e['tipo']] = [$e['resultado'], $e['processado_em'] !== null];
}
ksort($resultados99);
conferir('Os eventos gravados pelo webhook são processados: o orderNew vira pedido, o resto tem um resultado', [$feitos99, $novos99, $resultados99], [5, 1, [
    'desconhecido' => ['ignorado', true], 'imageAuditStatus' => ['ignorado', true], 'orderCancel' => ['pedido_desconhecido', true],
    'orderNew' => ['pedido_criado', true], 'shopStatus' => ['loja_1', true],
]]);
conferir('shopStatus: a conexão guarda que a loja está aberta', $food99->conexao()['status_loja'], 'aberta');
conferir('Confirmação automática: token pedido e o confirm sai com o order_id da documentação', [
    $caminhos99(), $chamadas99[1]['corpo'] ?? null,
], [['/v1/auth/authtoken/get', '/v1/order/order/confirm'], '{"auth_token":"TOKEN-ETAPA4","order_id":1152921547153933576}']);
$id99 = (int) App\Core\Banco::conexao()->query("SELECT pedido_id FROM food99_pedidos WHERE food99_id = '1152921547153933576'")->fetchColumn();
$p99 = $pedidos->porId($id99);
conferir('Pedido convertido: origem, tipo, cliente, endereço pelo nome do ponto, coordenadas, cartão e valores da 99Food', [
    $p99['origem'], $p99['tipo'], $p99['status'], $p99['cliente_nome'], $p99['cliente_telefone'], $p99['endereco_rua'], $p99['endereco_numero'],
    (float) $p99['entrega_lat'], $p99['pagamento'], (int) $p99['subtotal_centavos'], (int) $p99['taxa_entrega_centavos'], (int) $p99['total_centavos'],
], ['99food', 'entrega', 'novo', 'Cliente 99Food', '', 'R. Congonhas, 405', 's/n', -19.94406, 'cartao', 2000, 500, 2500]);
conferir('Itens com o preço cheio, complementos e peso nas observações', array_map(static fn (array $i): array => [$i['nome'], (int) $i['quantidade'], (int) $i['preco_unit_centavos'], $i['observacoes']], $p99['itens']), [
    ['King Jr. Hamburguesa de Pollo', 1, 7500, '1x Amiguito Pollo, 1x Papas Chicas · 500 g'],
    ['King Jr. Hamburguesa de Queso', 1, 7500, '1x Hamburguesa con queso · 500 g'],
]);
$b99 = $p99['plataforma'];
conferir('Bloco plataforma: 99Food nº order_index, order_id completo, confirmado, pago online, telefone com ramal, promoções', [
    $b99['nome'], $b99['display_id'], $b99['id_completo'], $b99['rotulo'], $b99['confirmado'], $b99['pago_online'], $b99['pagamento_texto'],
    $b99['telefone'], $b99['localizador'], $b99['entrega_da_plataforma'], $b99['prazo_confirmacao_min'], $b99['cupons'], $p99['ifood'],
], ['99Food', '2', '1152921547153933576', 'Confirmado', true, true, 'Pago online na 99Food (Cartão)', '06234421637', '56244631', false, 5, [
    'Promoção de R$ 75,00 · a loja paga R$ 37,50', 'Promoção de R$ 15,00 · a loja paga R$ 15,00',
], null]);
conferir('Pedido da 99Food não é editável e não aceita entregador pelo painel', [
    codigoDoErro(fn () => $servico->editar($id99, ['itens' => []])), App\Integrations\Plataformas::eDePlataforma($p99),
], ['409 pedido_99food', true]);

$reenvio99 = str_replace('"timestamp": 1615432308', '"timestamp": 1615432999', $exemplo99);
$food99->receberWebhook($reenvio99, md5($reenvio99 . $segredo99));
$chamadas99 = [];
[$feitos99, $novos99] = $food99->processarEventos(20);
conferir('O mesmo pedido de novo (outro corpo): não entra duas vezes e nada sai para a 99Food', [
    $feitos99, $novos99, (int) App\Core\Banco::conexao()->query("SELECT COUNT(*) FROM food99_pedidos WHERE food99_id = '1152921547153933576'")->fetchColumn(), count($chamadas99),
], [1, 0, 1, 0]);

echo "\n99FOOD: O KANBAN RESPONDE\n";
$cfg99->salvar(['whatsapp_loja' => '+55 (11) 91234-5678']);
$chamadas99 = [];
$servico->mudarStatus($id99, 'em_preparo', null, $dono);
conferir('Em preparo: nada vai para a 99Food (a confirmação já saiu)', count($chamadas99), 0);
$servico->mudarStatus($id99, 'pronto', null, $dono);
$servico->mudarStatus($id99, 'saiu_entrega', null, $dono);
$servico->mudarStatus($id99, 'concluido', null, $dono);
conferir('Entrega da loja: pronto, saiu (com entregador e telefone da loja) e entregue, nessa ordem', [
    $caminhos99(), json_decode((string) ($chamadas99[1]['corpo'] ?? ''), true)['courier_info'] ?? null,
], [['/v1/order/order/ready', '/v1/order/selfdelivery/dispatch', '/v1/order/order/delivered'], [
    'courier_name' => 'Entregador da loja', 'courier_first_name' => 'Entregador', 'courier_last_name' => 'da loja', 'courier_phone_code' => '+55', 'courier_phone' => '11912345678',
]]);

// Pedido da entrega da 99Food, em dinheiro (simulado: nada sai para a 99Food).
$chamadas99 = [];
$sim99 = $food99->simularPedido(Food99::ENTREGA_DA_99, true);
$ps = $pedidos->porId($sim99['id']);
conferir('Simulado, entrega da 99Food em dinheiro: taxa é da 99Food, o entregador paga à loja e o código de coleta aparece', [
    $ps['origem'], $ps['tipo'], $ps['pagamento'], (int) $ps['taxa_entrega_centavos'], $ps['plataforma']['entrega_da_plataforma'], $ps['plataforma']['pago_online'],
    $ps['plataforma']['a_cobrar_centavos'] > 0, str_contains($ps['plataforma']['pagamento_texto'], 'ele paga R$'), $ps['plataforma']['codigo_coleta'] !== '',
    $ps['plataforma']['simulado'], $ps['plataforma']['confirmado'], count($chamadas99),
], ['99food', 'entrega', 'dinheiro', 0, true, false, true, true, true, true, true, 0]);
$servico->mudarStatus($sim99['id'], 'pronto', null, $dono);
$servico->mudarStatus($sim99['id'], 'saiu_entrega', null, $dono);
$acoesSim = App\Core\Banco::conexao()->prepare('SELECT acao, estado FROM food99_acoes WHERE pedido_id = ? ORDER BY id');
$acoesSim->execute([$sim99['id']]);
conferir('Entrega da 99Food: "saiu" não existe para a loja (o entregador é da 99Food); simulado não chama a 99Food', [$acoesSim->fetchAll(), count($chamadas99)], [
    [['acao' => 'confirmar', 'estado' => 'feita'], ['acao' => 'pronto', 'estado' => 'feita']], 0,
]);

$ret99 = $food99->simularPedido(Food99::RETIRADA);
$pr = $pedidos->porId($ret99['id']);
conferir('Simulado, retirada: sem endereço e sem taxa, com o código de retirada', [$pr['tipo'], $pr['endereco_rua'], (int) $pr['taxa_entrega_centavos'], $pr['plataforma']['codigo_coleta'] !== ''], ['retirada', null, 0, true]);

echo "\n99FOOD: A 99FOOD MOVE O QUADRO\n";
$evento99 = static function (string $tipo, string $id) use ($food99, $segredo99, $loja99): void {
    $corpo = json_encode(['app_id' => 1, 'app_shop_id' => $loja99, 'type' => $tipo, 'timestamp' => random_int(1, PHP_INT_MAX), 'data' => ['order_id' => $id]]);
    $food99->receberWebhook($corpo, md5($corpo . $segredo99));
    $food99->processarEventos(5);
};
$idRet99 = $pr['plataforma']['id_completo'];
$evento99('orderReady', $idRet99);
conferir('orderReady: a retirada vai para "aguardando retirada" (só para frente)', $pedidos->porId($ret99['id'])['status'], 'aguardando_retirada');
$evento99('orderPartialCancel', $idRet99);
conferir('orderPartialCancel: o cartão avisa para conferir no app da 99Food', $pedidos->porId($ret99['id'])['plataforma']['alerta'], 'Parte do pedido foi cancelada. Confira os itens no app da 99Food.');
$evento99('orderFinish', $idRet99);
conferir('orderFinish: concluído no quadro', [$pedidos->porId($ret99['id'])['status'], $pedidos->porId($ret99['id'])['plataforma']['rotulo']], ['concluido', 'Concluído']);

$canc99 = $food99->simularPedido();
$chamadas99 = [];
$evento99('orderCancel', $pedidos->porId($canc99['id'])['plataforma']['id_completo']);
$pc = $pedidos->porId($canc99['id']);
$motivoCanc99 = App\Core\Banco::conexao()->query("SELECT motivo FROM pedido_status_historico WHERE pedido_id = {$canc99['id']} AND status = 'cancelado'")->fetchColumn();
conferir('orderCancel: cancelado no quadro com o motivo, sem chamar a 99Food de volta', [$pc['status'], $motivoCanc99, $pc['plataforma']['rotulo'], count($chamadas99)], ['cancelado', 'Cancelado na 99Food', 'Cancelado', 0]);

echo "\n99FOOD: CANCELAR, FALHAS E TOKEN\n";
// Pedidos reais (não simulados) para ver o que sai para a 99Food.
$real99 = static function (string $id) use ($exemplo99, $food99, $segredo99): int {
    $corpo = str_replace('1152921547153933576', $id, $exemplo99);
    $food99->receberWebhook($corpo, md5($corpo . $segredo99));
    $food99->processarEventos(5);
    return (int) App\Core\Banco::conexao()->query("SELECT pedido_id FROM food99_pedidos WHERE food99_id = '{$id}'")->fetchColumn();
};
$chamadas99 = [];
$c1 = $real99('5764607801871631001');
$c2 = $real99('5764607801871631002');
$servico->mudarStatus($c1, 'cancelado', 'Acabou o molho', $dono, '1010');
$servico->mudarStatus($c2, 'cancelado', 'O motoboy quebrou a moto', $dono);
$cancelamentos99 = array_values(array_filter(array_map(static fn (array $c): ?string => $c['caminho'] === '/v1/order/order/cancel' ? $c['corpo'] : null, $chamadas99)));
conferir('Cancelar: com um motivo da lista vai o reason_id; sem ele, "Outro motivo" com o texto escrito', $cancelamentos99, [
    '{"auth_token":"TOKEN-ETAPA4","order_id":5764607801871631001,"reason_id":1010,"reason":"Acabou o molho"}',
    '{"auth_token":"TOKEN-ETAPA4","order_id":5764607801871631002,"reason_id":1080,"reason":"O motoboy quebrou a moto"}',
]);

$respostas99['#/order/confirm$#'] = static fn (): array => $resposta99(10002, null, 'order status invalid');
$f1 = $real99('5764607801871631003');
$pf = $pedidos->porId($f1);
conferir('Confirmação recusada (10002): desiste na hora, o cartão mostra a falha e o erro guarda o requestId', [
    $pf['plataforma']['falhas'], $pf['plataforma']['confirmado'], str_contains((string) $food99->conexao()['ultimo_erro'], 'req-10002'),
], [1, false, true]);

$vezes99 = 0;
$respostas99['#/order/confirm$#'] = static function () use (&$vezes99, $resposta99): array {
    return ++$vezes99 === 1 ? $resposta99(10102, null, 'auth_token expired') : $resposta99(0, true);
};
$f2 = $real99('5764607801871631004');
$estado99 = App\Core\Banco::conexao()->query("SELECT estado, tentativas FROM food99_acoes WHERE pedido_id = {$f2}")->fetch();
conferir('Token vencido numa ação (10102): o token é descartado e a ação fica pendente para a próxima volta', [$estado99['estado'], (int) $estado99['tentativas'], $food99->conexao()['token_expira_em']], ['pendente', 1, '2000-01-01 00:00:00']);
App\Core\Banco::conexao()->exec("UPDATE food99_acoes SET proxima_em = '2000-01-01 00:00:00' WHERE pedido_id = {$f2}");
$liberarLimites99();
$food99->processarAcoes(5);
conferir('Na volta seguinte: token novo e a confirmação sai', [$pedidos->porId($f2)['plataforma']['confirmado'], $vezes99], [true, 2]);
unset($respostas99['#/order/confirm$#']);

$cfg99->salvar(['food99_confirmar_auto' => '0']);
$chamadas99 = [];
$f3 = $real99('5764607801871631005');
conferir('Confirmação automática desligada: o pedido entra sem confirmar; mover para "em preparo" confirma', [$pedidos->porId($f3)['plataforma']['confirmado'], count($chamadas99)], [false, 0]);
$servico->mudarStatus($f3, 'em_preparo', null, $dono);
conferir('...e a confirmação sai ao mover', [$caminhos99(), $pedidos->porId($f3)['plataforma']['confirmado']], [['/v1/order/order/confirm'], true]);
$cfg99->salvar(['food99_confirmar_auto' => '1']);

$evento99('orderConfirm', '5764607801871631003');
conferir('orderConfirm (confirmado pelo app da loja): marca confirmado mesmo com a nossa chamada recusada', $pedidos->porId($f1)['plataforma']['confirmado'], true);

echo "\n99FOOD: CICLO, IMPRESSÃO E FATURAMENTO\n";
App\Core\Banco::conexao()->exec("UPDATE food99_conexao SET proximo_ciclo_em = NULL");
conferir('Ciclo sem trabalho não roda', $food99->cicloSeHora()['rodou'], false);
$corpoCiclo = str_replace('1152921547153933576', '5764607801871631006', $exemplo99);
$food99->receberWebhook($corpoCiclo, md5($corpoCiclo . $segredo99));
$ciclo1 = $food99->cicloSeHora();
$food99->receberWebhook(str_replace('5764607801871631006', '5764607801871631007', $corpoCiclo), md5(str_replace('5764607801871631006', '5764607801871631007', $corpoCiclo) . $segredo99));
$ciclo2 = $food99->cicloSeHora();
conferir('Ciclo: processa o pedido novo; outro ciclo antes de 4 s não roda (trava no banco)', [$ciclo1['rodou'], $ciclo1['pedidos'], $ciclo2['rodou']], [true, 1, false]);
conferir('Processo de fundo e painel chamam o ciclo da 99Food, num try separado do iFood', [
    str_contains((string) file_get_contents(dirname(__DIR__) . '/bin/ifood.php'), '(new Food99())->cicloSeHora()'),
    str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Controllers/AdminPedidoController.php'), 'Food99())->cicloSeHora()'),
], [true, true]);

$agente99 = new AgenteImpressao();
$cfg99->salvar(['impressao_origens' => json_encode(['cardapio', 'ifood']), 'impressao_origens_v2' => '']);
$antes99 = $agente99->ajustes()['origens'];
$agente99->salvarAjustes(['modo' => 'navegador', 'linguagem' => 'escpos', 'largura_mm' => 58, 'altura_mm' => 0, 'margem_mm' => 3, 'fonte' => 'm', 'vias' => 1, 'origens' => ['cardapio', 'ifood']]);
conferir('Impressão: lista gravada antes da 99Food imprime a 99Food; gravada de novo na tela, vale o que foi marcado', [$antes99, $agente99->ajustes()['origens']], [['cardapio', 'ifood', '99food'], ['cardapio', 'ifood']]);
$cfg99->salvar(['impressao_origens' => '']);
conferir('Faturamento conhece o canal 99Food e a comanda diz a origem', [App\Services\FaturamentoService::CANAIS['99food'] ?? null, str_contains($texto(Comanda::linhas($pedidos->porId($id99), ['nome_loja' => 'X', 'com_preco' => false])), '99Food')], ['99Food', true]);
$cfg99->salvar(['whatsapp_loja' => '']);

// ---------- 99Food: painel, cancelamento, comanda e LGPD (Etapa 5, D171) ----------
echo "\n99FOOD: TELA DO PAINEL\n";
$liberarLimites99();
$respostas99 = [];
$sit99 = $food99->situacao();
$json99 = (string) json_encode($sit99);
conferir('Situação: credenciais do ambiente (não editáveis), endereço do webhook e nada de secret nem token', [
    $sit99['modo'], $sit99['credenciais']['origem'], $sit99['credenciais']['editavel'], str_ends_with($sit99['webhook']['url'], '/webhook/99food'),
    str_contains($json99, $segredo99), str_contains($json99, 'auth_token'), $sit99['pausas'][4], $sit99['motivos_pausa'][1003],
], ['real', 'ambiente', false, true, false, false, 'Até o fim do dia', 'Falta de ingrediente']);
conferir('Credenciais no ambiente: a tela não grava nem remove', [
    codigoDoErro(fn () => $food99->salvarCredenciais('123', 'x')), codigoDoErro(fn () => $food99->removerCredenciais()),
], ['409 food99_credenciais_no_ambiente', '409 food99_credenciais_no_ambiente']);

Env::definir('FOOD99_APP_ID', '');
Env::definir('FOOD99_APP_SECRET', '');
$cfg99->salvar(['food99_app_id' => '', 'food99_app_secret' => '']);
conferir('Sem credenciais: modo simulado, e conectar pede as credenciais', [$food99->situacao()['modo'], codigoDoErro(fn () => $food99->conectar())], ['simulado', '409 food99_sem_credenciais']);
conferir('Validação: App ID com letras e sem secret; secret com espaço', [
    $camposDoErro(fn () => $food99->salvarCredenciais('abc', '')), $camposDoErro(fn () => $food99->salvarCredenciais('123456', 'tem espaco no meio')),
], [['app_id', 'app_secret'], ['app_secret']]);
App\Core\Banco::conexao()->exec("UPDATE food99_conexao SET auth_token = 'velho', token_expira_em = '2999-01-01 00:00:00', estado = 'conectado'");
$salvo99 = $food99->salvarCredenciais(' 1152921557674426642 ', $segredo99);
conferir('Credenciais pela tela: App ID salvo, secret cifrado no banco (nunca volta); App ID trocado esquece a loja e o token do aplicativo antigo', [
    $salvo99['credenciais']['origem'], $salvo99['credenciais']['app_id'], $salvo99['credenciais']['secret_salvo'],
    str_contains((string) $cfg99->get('food99_app_secret', ''), $segredo99), Food99Api::credenciais()['secret'] === $segredo99,
    $salvo99['estado'], str_contains((string) json_encode($salvo99), $segredo99),
], ['painel', '1152921557674426642', true, false, true, 'sem_loja', false]);
App\Core\Banco::conexao()->prepare('UPDATE food99_conexao SET app_shop_id = ? WHERE id = 1')->execute([$loja99]);
$food99->salvarCredenciais('1152921557674426642', '');
conferir('Mesmo App ID, secret em branco: a loja ligada continua', $food99->appShopId(), $loja99);
conferir('Secret em branco mantém o salvo', Food99Api::credenciais()['secret'], $segredo99);

$respostas99['#/authtoken/get$#'] = static fn (): array => $resposta99(0, ['auth_token' => 'tok-painel', 'token_expiration_time' => time() + 86400 * 30]);
$conectou = $food99->conectar();
conferir('Conectar: pede o token e a tela mostra a loja conectada', [$conectou['ok'], $conectou['situacao']['estado'], $conectou['situacao']['token_expira_em'] !== null], [true, 'conectado', true]);

echo "\n99FOOD: ABRIR, PAUSAR E FECHAR A LOJA\n";
conferir('Pausar sem tempo e sem motivo; ação desconhecida', [
    $camposDoErro(fn () => $food99->mudarLoja('pausar')), $camposDoErro(fn () => $food99->mudarLoja('sumir')),
], [['pausa', 'motivo_pausa'], ['acao']]);
$chamadas99 = [];
$pausou = $food99->mudarLoja('pausar', 2, 1003);
$corpoPausa = json_decode((string) $chamadas99[0]['corpo'], true);
conferir('Pausar: setStatus com store_status 3, auto_switch 2 (volta sozinha), tempo e motivo; a tela mostra "pausando"', [
    $chamadas99[0]['caminho'], $corpoPausa['store_status'], $corpoPausa['auto_switch'], $corpoPausa['pause_time'], $corpoPausa['pause_reason_code'], $corpoPausa['auth_token'], $pausou['status_loja'],
], ['/v1/shop/shop/setStatus', 3, 2, 2, 1003, 'tok-painel', 'pausando']);
conferir('Uma mudança por minuto: a segunda é recusada sem chamar a 99Food', [codigoDoErro(fn () => $food99->mudarLoja('abrir')), count($chamadas99)], ['429 food99_loja', 1]);
$liberarLimites99();
$respostas99['#/shop/shop/setStatus$#'] = static fn (): array => $resposta99(56101, null, 'Incorrect store status');
conferir('A 99Food recusa (loja fechada não pausa): o erro chega à tela com o requestId', codigoDoErro(fn () => $food99->mudarLoja('pausar', 1, 1006)), '502 food99_loja');
unset($respostas99['#/shop/shop/setStatus$#']);
$liberarLimites99();
$chamadas99 = [];
$food99->mudarLoja('fechar');
conferir('Fechar: store_status 2', [json_decode((string) $chamadas99[0]['corpo'], true)['store_status'], $food99->situacao()['status_loja']], [2, 'fechando']);
$liberarLimites99();

echo "\n99FOOD: CANCELAR PELO PAINEL\n";
$motivosRet = array_column($food99->motivosDeCancelamento($ret99['id'])['motivos'], 'codigo');
$motivosLoja = array_column($food99->motivosDeCancelamento($canc99['id'])['motivos'], 'codigo');
conferir('Lista fixa da 99Food: "sem entregador", "fora da área" e "área de risco" só na entrega da loja; pedido de fora não tem lista', [
    $food99->motivosDeCancelamento($ret99['id'])['origem'], in_array('1060', $motivosRet, true), in_array('1072', $motivosRet, true), in_array('1080', $motivosRet, true),
    in_array('1060', $motivosLoja, true), in_array('1071', $motivosLoja, true), $food99->motivosDeCancelamento(999999)['origem'],
], ['99food', false, false, true, true, true, 'nenhum']);

echo "\n99FOOD: CARTÃO, DETALHE E COMANDA\n";
$bSim = $pedidos->porId($sim99['id'])['plataforma'];
$bRet = $pedidos->porId($ret99['id'])['plataforma'];
conferir('Bloco da 99Food: artigo "a" e "o entregador paga" só na entrega da 99Food em dinheiro', [
    $bSim['artigo'], $bSim['pago_pelo_entregador'], $bRet['pago_pelo_entregador'], App\Integrations\Plataformas::comArtigo($bSim, 'em'), App\Integrations\Plataformas::comArtigo(['nome' => 'iFood', 'artigo' => 'o'], 'de'),
], ['a', true, false, 'na 99Food', 'do iFood']);
$comandaSim = $texto(Comanda::linhas($pedidos->porId($sim99['id']), ['nome_loja' => 'X', 'com_preco' => false]));
conferir('Comanda da entrega da 99Food em dinheiro: ID completo, "Entregador da 99Food" e receber do entregador (não "cobrar")', [
    str_contains($comandaSim, 'ID 99Food: ' . $bSim['id_completo']), str_contains($comandaSim, 'Entregador da 99Food'),
    str_contains($comandaSim, 'DO ENTREGADOR') || str_contains($comandaSim, 'O ENTREGADOR PAGA NA COLETA'), str_contains($comandaSim, 'COBRAR'),
], [true, true, true, false]);
$comandaIfood = $texto(Comanda::linhas($pedidos->porId($simulado['id']), ['nome_loja' => 'X', 'com_preco' => false]));
conferir('Comanda do iFood continua igual: "Entregador do iFood" e sem linha de ID completo', [str_contains($comandaIfood, 'ID iFood:'), str_contains($comandaIfood, 'Entregador do iFood') || !str_contains($comandaIfood, 'Entregador d')], [false, true]);

echo "\n99FOOD: LGPD\n";
$pdo99 = App\Core\Banco::conexao();
$velho = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
$pdo99->prepare('UPDATE food99_pedidos SET criado_em = ? WHERE pedido_id = ?')->execute([$velho, $sim99['id']]);
$pdo99->prepare("UPDATE food99_eventos SET recebido_em = ? WHERE corpo IS NOT NULL AND processado_em IS NOT NULL")->execute([$velho]);
$pdo99->exec("INSERT INTO food99_eventos (id, tipo, food99_pedido, recebido_em, corpo) VALUES ('lgpd-pendente', 'orderNew', '1', '{$velho}', '{\"x\":1}')");
$limpo = (new App\Services\Privacidade())->aplicarRetencao();
$linhaVelha = $pdo99->query("SELECT dados, telefone FROM food99_pedidos WHERE pedido_id = {$sim99['id']}")->fetch();
$linhaNova = $pdo99->query("SELECT dados, telefone FROM food99_pedidos WHERE pedido_id = {$ret99['id']}")->fetch();
conferir('Depois de 30 dias: o pedido guardado perde o endereço e o telefone, mantém valores e o ID de 64 bits; o recente fica igual', [
    $limpo['food99'] > 0, str_contains($linhaVelha['dados'], 'receive_address'), $linhaVelha['telefone'], str_contains($linhaVelha['dados'], '"price"'),
    str_contains($linhaVelha['dados'], $bSim['id_completo']), str_contains($linhaNova['dados'], 'receive_address'),
], [true, false, '', true, true, true]);
conferir('Webhooks processados há mais de 30 dias perdem o corpo; o que ainda não foi processado fica', [
    (int) $pdo99->query("SELECT COUNT(*) FROM food99_eventos WHERE recebido_em = '{$velho}' AND processado_em IS NOT NULL AND corpo IS NOT NULL")->fetchColumn(),
    $pdo99->query("SELECT corpo FROM food99_eventos WHERE id = 'lgpd-pendente'")->fetchColumn(),
], [0, '{"x":1}']);
$pdo99->exec("DELETE FROM food99_eventos WHERE id = 'lgpd-pendente'");

conferir('Tela registrada: rota, permissão, menu e módulo do navegador', [
    str_contains((string) file_get_contents(dirname(__DIR__) . '/config/routes.php'), "'/api/admin/99food/loja'"),
    App\Core\Acesso::MAPA['/api/admin/99food'] ?? null, App\Controllers\PainelController::TELAS['99food']['grupo'] ?? null,
    str_contains((string) file_get_contents(dirname(__DIR__) . '/public/assets/js/painel/roteador.js'), "'99food': () => import('./food99.js')"),
], [true, ['99food'], 'Integrações', true]);

echo "\n99FOOD: RETIRADA E VALOR DO ENTREGADOR (Etapa 6)\n";
$variante99 = static function (string $id, array $troca) use ($exemplo99, $food99, $segredo99): int {
    $corpo = str_replace(array_keys($troca), array_values($troca), str_replace('1152921547153933576', $id, $exemplo99));
    $food99->receberWebhook($corpo, md5($corpo . $segredo99));
    $food99->processarEventos(5);
    return (int) App\Core\Banco::conexao()->query("SELECT pedido_id FROM food99_pedidos WHERE food99_id = '{$id}'")->fetchColumn();
};
$retReal = $variante99('5764607801871631101', ['"delivery_type": 2' => '"delivery_type": 0', '"fulfillment_mode": 0' => '"fulfillment_mode": 1']);
foreach (['em_preparo', 'pronto', 'aguardando_retirada'] as $etapa) {
    $servico->mudarStatus($retReal, $etapa, null, $dono);
}
$chamadas99 = [];
$servico->mudarStatus($retReal, 'concluido', null, $dono);
conferir('Retirada concluída no quadro: Confirm Order Pickup (finish) com o order_id de 64 bits como número', [
    $caminhos99(), $chamadas99[0]['corpo'] ?? null,
], [['/v1/order/order/finish'], '{"auth_token":"tok-painel","order_id":5764607801871631101}']);

$dinReal = $variante99('5764607801871631102', ['"delivery_type": 2' => '"delivery_type": 1', '"pay_type": 1' => '"pay_type": 2', '"pay_method": 1' => '"pay_method": 2', '"pay_channel": 150' => '"pay_channel": 153']);
$bDin = $pedidos->porId($dinReal)['plataforma'];
conferir('Entrega da 99Food em dinheiro sem shop_paid_money: entra sem valor e esperando a 99Food chamar o entregador', [
    $bDin['pago_pelo_entregador'], $bDin['a_cobrar_centavos'], str_contains($bDin['pagamento_texto'], 'chega quando a 99Food chamar o entregador'),
], [true, 0, true]);
$pdo99 = App\Core\Banco::conexao();
$envelhecer99 = static fn () => $pdo99->prepare('UPDATE food99_pedidos SET atualizado_em = ? WHERE pedido_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 120), $dinReal]);
$envelhecer99();
$respostas99['#/order/order/detail$#'] = static fn (): array => $resposta99(0, ['order_id' => 5764607801871631102, 'status' => 200, 'price' => ['shop_paid_money' => 0]]);
$chamadas99 = [];
conferir('Antes de a 99Food chamar o entregador: consulta o pedido (GET com auth_token e order_id na URL) e continua sem valor', [
    $food99->buscarValorDoEntregador(3), $chamadas99[0]['metodo'] ?? null, $chamadas99[0]['caminho'] ?? null, $chamadas99[0]['consulta'] ?? null,
], [0, 'GET', '/v1/order/order/detail', ['auth_token' => 'tok-painel', 'order_id' => '5764607801871631102']]);
$chamadas99 = [];
conferir('Consultado há menos de 1 minuto: não consulta de novo', [$food99->buscarValorDoEntregador(3), count($chamadas99)], [0, 0]);
$envelhecer99();
$respostas99['#/order/order/detail$#'] = static fn (): array => $resposta99(0, ['order_id' => 5764607801871631102, 'status' => 400, 'price' => ['shop_paid_money' => 2300]]);
conferir('A 99Food chamou o entregador: o valor chega e o cartão passa a "receber R$ 23,00 do entregador"', [
    $food99->buscarValorDoEntregador(3), $pedidos->porId($dinReal)['plataforma']['a_cobrar_centavos'],
    str_contains($pedidos->porId($dinReal)['plataforma']['pagamento_texto'], 'ele paga R$ 23,00'),
], [1, 2300, true]);
$envelhecer99();
$chamadas99 = [];
conferir('Com o valor, o pedido sai da lista de consulta', [$food99->buscarValorDoEntregador(3), count($chamadas99)], [0, 0]);
unset($respostas99['#/order/order/detail$#']);

echo "\n99FOOD: LIGAR E DESLIGAR A LOJA PELO LINK (D173)\n";
$liberarLimites99();
$chamadas99 = [];
$desligou = $food99->desligarLoja();
conferir('Desligar loja: Unbind Store com o token, e a loja é esquecida aqui (a tela volta para "ligar a loja")', [
    $caminhos99(), json_decode((string) ($chamadas99[0]['corpo'] ?? ''), true), $desligou['estado'], $desligou['app_shop_id'], $food99->token(),
], [['/v1/shop/shop/unbind'], ['auth_token' => 'tok-painel'], 'sem_loja', '', null]);
conferir('Sem loja: conectar pede para ligar a loja primeiro', codigoDoErro(fn () => $food99->conectar()), '409 food99_sem_loja');

$respostas99['#/authorizationpage/getUrl$#'] = static fn (): array => $resposta99(0, ['url' => 'https://merchant.99app.com/pt-BR/manager/app-authorize?app_id=1152921557674426642&time=1&sign=abc']);
$chamadas99 = [];
$comLink = $food99->gerarLink();
$food99->gerarLink();
conferir('Gerar link: POST getUrl com o app_id como número; o link fica guardado (pedir de novo não chama a 99Food)', [
    $caminhos99(), $chamadas99[0]['corpo'] ?? null, str_starts_with((string) $comLink['link']['url'], 'https://merchant.99app.com/'), $comLink['link']['expira_em'] !== null,
], [['/v1/auth/authorizationpage/getUrl'], '{"app_id":1152921557674426642}', true, true]);
$chamadas99 = [];
$food99->gerarLink(true);
conferir('"Gerar outro link" chama a 99Food de novo', count($chamadas99), 1);
$respostas99['#/authorizationpage/getUrl$#'] = static fn (): array => $resposta99(10001, null, 'system error');
conferir('A 99Food não devolve o link: erro na tela com o requestId', codigoDoErro(fn () => $food99->gerarLink(true)), '502 food99_link');
$respostas99['#/authorizationpage/getUrl$#'] = static fn (): array => $resposta99(0, ['url' => 'javascript:alert(1)']);
conferir('Link que não é https é recusado', codigoDoErro(fn () => $food99->gerarLink(true)), '502 food99_link');
unset($respostas99['#/authorizationpage/getUrl$#']);

$ligar99 = static function (array $lojas, string $status) use ($food99, $segredo99): void {
    $corpo = (string) json_encode(['app_id' => 1, 'type' => 'shopBindStatus', 'timestamp' => random_int(1, PHP_INT_MAX), 'data' => ['appShopIDList' => $lojas, 'bindStatus' => $status]]);
    $food99->receberWebhook($corpo, md5($corpo . $segredo99));
    $food99->processarEventos(5);
};
$liberarLimites99();
$respostas99['#/authtoken/get$#'] = static fn (): array => $resposta99(0, ['auth_token' => 'tok-loja-nova', 'token_expiration_time' => time() + 86400]);
$chamadas99 = [];
$ligar99(['b2a0e81c-3af9-44c1-9a5f-6ea112d91918'], 'bind');
$ligada99 = $food99->situacao();
conferir('O superadministrador autorizou: o webhook shopBindStatus liga a loja, o link some e o token sai na hora com o app_shop_id dela', [
    $ligada99['app_shop_id'], $ligada99['estado'], $ligada99['link'], $chamadas99[0]['consulta']['app_shop_id'] ?? null,
], ['b2a0e81c-3af9-44c1-9a5f-6ea112d91918', 'conectado', null, 'b2a0e81c-3af9-44c1-9a5f-6ea112d91918']);
$ligar99(['outra-loja'], 'bind');
conferir('Outra loja autorizada depois: a ligada continua a mesma', $food99->appShopId(), 'b2a0e81c-3af9-44c1-9a5f-6ea112d91918');
$ligar99(['b2a0e81c-3af9-44c1-9a5f-6ea112d91918'], 'unbind');
conferir('Desligada pelo portal da 99Food: o webhook esquece a loja aqui', [$food99->appShopId(), $food99->situacao()['estado']], ['', 'sem_loja']);
App\Core\Banco::conexao()->prepare('UPDATE food99_conexao SET app_shop_id = ? WHERE id = 1')->execute([$loja99]);
$cfg99->salvar(['food99_app_id' => '', 'food99_app_secret' => '']);

Env::definir('FOOD99_APP_ID', '');
$cfg99->salvar(['food99_app_id' => '']);
Food99Api::trocarTransportePadrao(null);

echo "\nOS DOIS ESQUEMAS TÊM AS TABELAS NOVAS\n";
foreach (['schema.sqlite.sql', 'schema.pgsql.sql'] as $arquivo) {
    $sql = (string) file_get_contents(dirname(__DIR__) . '/database/' . $arquivo);
    conferir("{$arquivo}: ifood_conexao, ifood_pedidos, ifood_eventos, ifood_acoes e impressao_trabalhos", array_map(static fn (string $t): bool => str_contains($sql, "CREATE TABLE {$t} ("), ['ifood_conexao', 'ifood_pedidos', 'ifood_eventos', 'ifood_acoes', 'impressao_trabalhos']), [true, true, true, true, true]);
}

echo "\n" . ($falhas === 0 ? "Todos os {$total} testes passaram." : "{$falhas} de {$total} testes falharam.") . "\n";
exit($falhas === 0 ? 0 : 1);
