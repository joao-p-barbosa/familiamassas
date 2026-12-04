#!/usr/bin/env bash
# Backup diário do banco da Família Massas (docs/VPS.md, Etapa 4). Roda como root pelo timer do systemd.
#   - pg_dump no formato custom (-Fc), feito pelo superusuário dentro do contêiner do banco (nada sai pela rede);
#   - cifrado com age para a chave pública em BACKUP_AGE_DESTINATARIO (a chave privada NÃO fica na VPS);
#   - guarda 14 dias em /srv/backups/familiamassas (pasta só do root);
#   - se BACKUP_RCLONE_DESTINO estiver definido, envia a cópia cifrada para fora da VPS.
# Restaurar: docs/VPS.md, "Restaurar um backup".
set -euo pipefail   # pipefail: se o pg_dump falhar no meio do pipe, o script falha (no sh do Ubuntu passaria)

PASTA_APP=/srv/familiamassas/app/deploy/vps
DESTINO=/srv/backups/familiamassas
CONFIG=/srv/familiamassas/segredos/backup.env
DIAS=14

[ -f "$CONFIG" ] && . "$CONFIG"
: "${BACKUP_AGE_DESTINATARIO:?defina BACKUP_AGE_DESTINATARIO (chave pública do age) em $CONFIG}"

umask 077
mkdir -p "$DESTINO"
ARQUIVO="$DESTINO/familiamassas-$(date -u +%Y%m%d-%H%M%S).dump.age"

docker compose -f "$PASTA_APP/compose.yaml" exec -T db pg_dump -U postgres -Fc familiamassas \
  | age -r "$BACKUP_AGE_DESTINATARIO" -o "$ARQUIVO.parcial"
mv "$ARQUIVO.parcial" "$ARQUIVO"

# Um backup minúsculo quase sempre é um backup quebrado: falha alto para o alerta pegar.
TAMANHO=$(stat -c %s "$ARQUIVO")
if [ "$TAMANHO" -lt 10240 ]; then
  echo "[backup] ERRO: $ARQUIVO tem só $TAMANHO bytes" >&2
  exit 1
fi

find "$DESTINO" -name 'familiamassas-*.dump.age' -mtime +"$DIAS" -delete

if [ -n "${BACKUP_RCLONE_DESTINO:-}" ]; then
  rclone copy "$ARQUIVO" "$BACKUP_RCLONE_DESTINO" --quiet
fi

echo "[backup] ok: $ARQUIVO ($TAMANHO bytes)"
