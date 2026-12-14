<?php
// Versão 23 do esquema: cartão de crédito ou de débito.
//   * pedidos.cartao_tipo: 'credito' ou 'debito' no pedido pago no cartão (entrega e retirada). Vazio nos outros e nos antigos.
//   * recebimento_formas.cartao_tipo: o mesmo, em cada forma "cartao" do fechamento da comanda do salão (mesa e pra viagem).
// Só acrescenta colunas que aceitam vazio: nenhum pedido ou recebimento que já existe é alterado.
declare(strict_types=1);

return static function (PDO $pdo): void {
    $postgres = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    foreach (['pedidos', 'recebimento_formas'] as $tabela) {
        $colunas = $postgres
            ? $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = '{$tabela}'")->fetchAll(PDO::FETCH_COLUMN)
            : array_column($pdo->query("PRAGMA table_info({$tabela})")->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('cartao_tipo', $colunas, true)) {
            $pdo->exec("ALTER TABLE {$tabela} ADD COLUMN cartao_tipo TEXT CHECK (cartao_tipo IN ('credito', 'debito'))");
        }
    }
};
