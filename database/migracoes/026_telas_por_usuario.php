<?php
// Versão 26 do esquema: ajuste das telas por usuário (D176).
//   * usuarios.telas_mais: telas que a pessoa abre além das do perfil dela (lista JSON). Vazio = nenhuma.
//   * usuarios.telas_menos: telas do perfil que a pessoa não abre (lista JSON). Vazio = nenhuma.
// Só acrescenta colunas que aceitam vazio: todo usuário que já existe continua com as telas do perfil dele.
declare(strict_types=1);

return static function (PDO $pdo): void {
    $colunas = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        ? $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'usuarios'")->fetchAll(PDO::FETCH_COLUMN)
        : array_column($pdo->query('PRAGMA table_info(usuarios)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach (['telas_mais', 'telas_menos'] as $coluna) {
        if (!in_array($coluna, $colunas, true)) {
            $pdo->exec("ALTER TABLE usuarios ADD COLUMN {$coluna} TEXT");
        }
    }
};
