<?php
// Configuração do banco. Sem DB_DRIVER: Postgres se houver DATABASE_URL, senão SQLite (regra em App\Core\Banco::driver()).
// Lido por App\Core\Config::get('database.<chave>').
declare(strict_types=1);

use App\Core\Env;

return [
    'driver' => Env::get('DB_DRIVER'),                        // "sqlite", "pgsql" ou vazio (automático)
    'url' => Env::get('DATABASE_URL'),                        // connection string do Neon
    'sqlite_path' => Env::get('DB_SQLITE_PATH', 'storage/restaurante.sqlite'),
    'pg_schema' => Env::get('DB_PG_SCHEMA'),                  // schema alternativo (testes)
    'pg_dsn' => Env::get('DB_PG_DSN'),                        // alternativa à DATABASE_URL
    'pg_user' => Env::get('DB_PG_USER'),
    'pg_password' => Env::get('DB_PG_PASSWORD'),
];
