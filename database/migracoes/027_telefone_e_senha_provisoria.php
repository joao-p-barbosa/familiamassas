<?php
// Versão 27 do esquema: cadastro do usuário no modelo do Gregório (D179).
//   * usuarios.telefone: telefone da pessoa, só dígitos (com DDD). Vazio = não informado.
//   * usuarios.senha_provisoria: 1 = a senha foi definida por outra pessoa na tela Usuários; no próximo login a pessoa
//     cria a senha dela antes de abrir o painel. Quem já existe continua com a senha de hoje (0).
declare(strict_types=1);

return static function (PDO $pdo): void {
    $colunas = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        ? $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'usuarios'")->fetchAll(PDO::FETCH_COLUMN)
        : array_column($pdo->query('PRAGMA table_info(usuarios)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('telefone', $colunas, true)) {
        $pdo->exec('ALTER TABLE usuarios ADD COLUMN telefone TEXT');
    }
    if (!in_array('senha_provisoria', $colunas, true)) {
        $pdo->exec('ALTER TABLE usuarios ADD COLUMN senha_provisoria INTEGER NOT NULL DEFAULT 0');
    }
};
