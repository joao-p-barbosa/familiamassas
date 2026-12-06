<?php
// Versão 17 do esquema: número do pedido no dia (D139).
//   * pedidos.numero_dia: o número que o cliente, a atendente e a comanda veem; recomeça em 1 a cada dia da loja (meia-noite no
//     fuso da loja). pedidos.id continua sendo o número geral, que só cresce.
//   * contador_pedidos_dia: uma linha por dia, incrementada dentro da transação que grava o pedido.
//   * Pedidos antigos recebem o número do dia em que foram feitos, pela ordem de chegada.
declare(strict_types=1);

use App\Core\Relogio;

return static function (PDO $pdo): void {
    $pdo->exec('ALTER TABLE pedidos ADD COLUMN numero_dia INTEGER NOT NULL DEFAULT 0');
    $pdo->exec('CREATE TABLE contador_pedidos_dia (dia TEXT PRIMARY KEY, ultimo INTEGER NOT NULL)');

    $fuso = Relogio::fusoDaLoja();
    $utc = new DateTimeZone('UTC');
    $contagem = [];
    $atualiza = $pdo->prepare('UPDATE pedidos SET numero_dia = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, criado_em FROM pedidos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $dia = (new DateTimeImmutable((string) $p['criado_em'], $utc))->setTimezone($fuso)->format('Y-m-d');
        $contagem[$dia] = ($contagem[$dia] ?? 0) + 1;
        $atualiza->execute([$contagem[$dia], $p['id']]);
    }
    $grava = $pdo->prepare('INSERT INTO contador_pedidos_dia (dia, ultimo) VALUES (?, ?)');
    foreach ($contagem as $dia => $ultimo) {
        $grava->execute([$dia, $ultimo]);
    }
};
