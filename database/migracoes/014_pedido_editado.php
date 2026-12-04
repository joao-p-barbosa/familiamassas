<?php
// Versão 14 do esquema: pedido editado no painel (D125).
//   * pedidos.editado_em: quando a equipe alterou os itens ou o pagamento de um pedido ainda em andamento (o cliente errou).
//     O cartão do quadro mostra "Editado" e a comanda que sai de novo avisa "PEDIDO ALTERADO". NULL = nunca foi editado.
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec('ALTER TABLE pedidos ADD COLUMN editado_em TEXT');
};
