<?php
// Versão 15 do esquema: origem dos ingredientes principais de cada prato da casa (D127).
//   * item_origens: de qual grupo de ingredientes (ingredientes.grupo: Proteínas, Recheios...) o cliente escolhe a opção
//     principal do prato (ex.: Panqueca → Recheios). Uma linha por grupo: hoje o painel grava um só, mas a tabela já aceita
//     mais de um se um dia um prato combinar origens.
//   * Nenhum prato recebe origem aqui: sem linha, o prato continua fechado como antes (o cliente escolhe só o tamanho).
//     Pedidos já feitos não mudam: cada item guarda a própria montagem.
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec('CREATE TABLE item_origens (
      item_id INTEGER NOT NULL REFERENCES itens (id) ON DELETE CASCADE,
      grupo   TEXT NOT NULL,
      PRIMARY KEY (item_id, grupo)
    )');
};
