<?php
// Versão 19 do esquema: extrato das taxas de entrega (D141).
//   * pedidos.entrega_km: a distância estimada (linha reta, do ponto da loja ao ponto do cliente) gravada na hora do pedido.
//     Os pedidos de entrega antigos que tinham o ponto no mapa recebem a distância pelo ponto da loja de hoje.
//   * pedidos.entregador_id: quem fez a entrega (perfil Entregador, D142). NULL = ainda sem entregador.
declare(strict_types=1);

use App\Services\TaxaDeEntrega;

// Pode rodar sobre um banco de desenvolvimento que já tem alguma dessas colunas (trabalho do entregador em outro ramo): só entra o que falta.
return static function (PDO $pdo): void {
    $colunas = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        ? $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'pedidos'")->fetchAll(PDO::FETCH_COLUMN)
        : array_column($pdo->query('PRAGMA table_info(pedidos)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('entrega_km', $colunas, true)) {
        $pdo->exec('ALTER TABLE pedidos ADD COLUMN entrega_km REAL');
    }
    if (!in_array('entregador_id', $colunas, true)) {
        $pdo->exec('ALTER TABLE pedidos ADD COLUMN entregador_id INTEGER REFERENCES usuarios (id) ON DELETE SET NULL');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pedidos_entregador ON pedidos (entregador_id)');

    $loja = [];
    foreach ($pdo->query("SELECT chave, valor FROM configuracoes WHERE chave IN ('loja_lat', 'loja_lng')")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $loja[$c['chave']] = $c['valor'];
    }
    if (!is_numeric($loja['loja_lat'] ?? null) || !is_numeric($loja['loja_lng'] ?? null)) {
        return;   // sem o ponto da loja não há como estimar
    }
    $atualiza = $pdo->prepare('UPDATE pedidos SET entrega_km = ? WHERE id = ?');
    foreach ($pdo->query("SELECT id, entrega_lat, entrega_lng FROM pedidos WHERE tipo = 'entrega' AND entrega_lat IS NOT NULL AND entrega_lng IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $atualiza->execute([round(TaxaDeEntrega::km((float) $loja['loja_lat'], (float) $loja['loja_lng'], (float) $p['entrega_lat'], (float) $p['entrega_lng']), 2), $p['id']]);
    }
};
