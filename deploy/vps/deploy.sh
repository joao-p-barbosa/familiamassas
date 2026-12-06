#!/usr/bin/env bash
# Deploy da Família Massas na VPS. Roda como root, chamado pelo GitHub Actions (.github/workflows/deploy.yml)
# através do usuário "deploy" (sudo liberado só para este script). Passos de instalação: docs/VPS.md, "Deploy automático".
#
# Instalado em /usr/local/sbin/familiamassas-deploy (cópia): o que o root executa não muda por um push.
# Mudou este arquivo? Reinstale:  sudo install -m 750 -o root -g root /srv/familiamassas/app/deploy/vps/deploy.sh /usr/local/sbin/familiamassas-deploy
set -euo pipefail

APP=/srv/familiamassas/app

# Dois deploys ao mesmo tempo (dois merges seguidos) se atropelariam: o segundo espera de fora.
exec 9>/var/lock/familiamassas-deploy.lock
if ! flock -n 9; then
  echo "Já existe um deploy em andamento." >&2
  exit 1
fi

cd "$APP"
echo "==> Atualizando o código (main)"
git fetch --prune origin main
git checkout main
git merge --ff-only origin/main

TAG=$(git rev-parse --short HEAD)
echo "==> Subindo a versão $TAG"
cd deploy/vps
TAG="$TAG" docker compose up -d --build

echo "==> Conferindo os serviços"
sleep 8
docker compose ps
parados=$(docker compose ps --format '{{.Service}} {{.State}}' | grep -v ' running$' || true)
if [ -n "$parados" ]; then
  echo "ERRO: serviços fora do ar:" >&2
  echo "$parados" >&2
  docker compose logs --tail=40 >&2
  exit 1
fi

docker image prune -f >/dev/null
echo "==> Deploy $TAG concluído"
