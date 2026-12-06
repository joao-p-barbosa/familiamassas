<?php
// Versão 17 do esquema: número do pedido no dia (D139).
//   * pedidos.numero_dia: o número que o cliente, a atendente e a comanda veem; recomeça em 1 a cada dia da loja (meia-noite no
//     fuso da loja). pedidos.id continua sendo o número geral, que só cresce.
//   * contador_pedidos_dia: uma linha por dia, incrementada dentro da transação que grava o pedido.
//   * Pedidos antigos recebem o número do dia em que foram feitos, pela ordem de chegada.
// Pode rodar mais de uma vez: um banco de desenvolvimento que já passou pela versão 17 de outro ramo recebe só o que falta.
declare(strict_types=1);

use App\Core\Relogio;

return static function (PDO $pdo): void {
    $temColuna = static function (string $tabela, string $coluna) use ($pdo): bool {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $c = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
            $c->execute([$tabela, $coluna]);
            return (int) $c->fetchColumn() > 0;
        }
        return in_array($coluna, array_column($pdo->query("PRAGMA table_info({$tabela})")->fetchAll(PDO::FETCH_ASSOC), 'name'), true);
    };
    if (!$temColuna('pedidos', 'numero_dia')) {
        $pdo->exec('ALTER TABLE pedidos ADD COLUMN numero_dia INTEGER NOT NULL DEFAULT 0');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS contador_pedidos_dia (dia TEXT PRIMARY KEY, ultimo INTEGER NOT NULL)');
    $pdo->exec('DELETE FROM contador_pedidos_dia');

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
