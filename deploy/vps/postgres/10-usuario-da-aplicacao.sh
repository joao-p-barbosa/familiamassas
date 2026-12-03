#!/bin/sh
# Roda UMA vez, quando o volume do banco é criado (docker-entrypoint-initdb.d).
# Cria o usuário da aplicação SEM poderes de administrador (menor privilégio): ele é dono só do banco familiamassas,
# não cria bancos nem usuários. O superusuário "postgres" fica só para manutenção e backup.
set -eu

if [ -z "${APP_DB_PASSWORD:-}" ] || [ "${#APP_DB_PASSWORD}" -lt 24 ]; then
  echo "APP_DB_PASSWORD ausente ou curta (mínimo 24 caracteres)." >&2
  exit 1
fi

# A senha vai como variável do psql (:'senha'), que o próprio psql escapa: nenhum caractere quebra o SQL.
psql -v ON_ERROR_STOP=1 -v senha="$APP_DB_PASSWORD" --username "$POSTGRES_USER" --dbname postgres <<'SQL'
CREATE ROLE familiamassas LOGIN PASSWORD :'senha' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
CREATE DATABASE familiamassas OWNER familiamassas ENCODING 'UTF8' TEMPLATE template0;
REVOKE ALL ON DATABASE familiamassas FROM PUBLIC;
GRANT CONNECT, TEMPORARY ON DATABASE familiamassas TO familiamassas;
SQL
