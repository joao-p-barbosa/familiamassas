# Família Massas na VPS (Hostinger, Ubuntu 26.04)

Guia de referência da migração da Render + Neon para a VPS própria. A execução é feita em etapas, uma de cada vez, validando o resultado antes de seguir. Nada aqui contém segredo: senhas e chaves ficam só na VPS, em `/srv/familiamassas/segredos`.

## Arquitetura

```text
Internet ──80/443──▶ [ Caddy ]  (deploy/borda; HTTPS de todos os domínios da VPS; único contêiner com porta publicada)
                        │  rede "borda" 172.30.0.0/24
                        ▼
                  [ web: Nginx ]  rate limit, cabeçalhos, só arquivos de /public, IP real (real_ip)
                        │  rede "backend" (com saída para a internet)
              ┌─────────┼──────────────┐
              ▼         ▼              ▼
        [ php: FPM ] [ ifood ]   [ conector: Node ]   ── WhatsApp, iFood, OpenRouter, Google
              │         │              │
              └─────────┴──────┬───────┘  rede "dados" (internal: sem internet, sem porta)
                               ▼
                        [ db: Postgres 18 ]  volume dados-pg; backup diário cifrado
```

| Pasta na VPS | Conteúdo | Dono / permissão |
|---|---|---|
| `/srv/borda` | `compose.yaml`, `Caddyfile`, `.env` (e-mail do Let's Encrypt) | root, 700 |
| `/srv/familiamassas/app` | clone do repositório (código, sem segredos) | root, 755 |
| `/srv/familiamassas/segredos` | `app.env`, `db.env`, `conector.env`, `backup.env` | root, 700 / arquivos 600 |
| `/srv/backups/familiamassas` | dumps do banco cifrados com `age` | root, 700 |

Regras que não se quebram:

1. Só o Caddy publica porta. O Docker escreve regras de iptables que passam por cima do UFW: um `ports:` em outro serviço fica aberto para a internet mesmo com o firewall fechado.
2. Nenhum contêiner roda com privilégio além do mínimo (`cap_drop: ALL`, `no-new-privileges`, sistema de arquivos somente leitura).
3. O usuário administrador da VPS **não** entra no grupo `docker` (o grupo equivale a root). Use `sudo docker ...`.
4. Dois servidores nunca falam com o WhatsApp ou com o iFood ao mesmo tempo (ver "Corte").

---

## Etapa 3: preparar e proteger a VPS

### 3.0 Antes de tudo (painel da Hostinger)

- Confirme que o **console web** (acesso sem SSH) abre. Ele é a saída de emergência se o SSH trancar.
- Tire um **snapshot** da VPS limpa.

### 3.1 Diagnóstico (só leitura)

```bash
cat /etc/os-release | head -4; uname -r
nproc; free -h; df -h /
ss -tulpn
systemctl list-units --type=service --state=running --no-pager | head -40
sshd -T 2>/dev/null | grep -E "^(port|permitrootlogin|passwordauthentication|pubkeyauthentication) "
journalctl -u ssh -u sshd --since "24 hours ago" --no-pager 2>/dev/null | grep -cE "Failed|Invalid user"
```

### 3.2 Atualizar o sistema e criar o administrador

Como root:

```bash
apt update && apt full-upgrade -y
adduser <usuario>                 # escolha um nome que não seja admin/root; senha forte (usada no sudo)
usermod -aG sudo <usuario>
```

No **seu computador** (PowerShell), gere a chave SSH se ainda não tiver uma (aceite o local padrão e defina uma frase-senha):

```powershell
ssh-keygen -t ed25519 -C "vps-hostinger"
Get-Content $env:USERPROFILE\.ssh\id_ed25519.pub
```

De volta à VPS, como root, instale a chave **pública** (a linha que começa com `ssh-ed25519`):

```bash
install -d -m 700 -o <usuario> -g <usuario> /home/<usuario>/.ssh
nano /home/<usuario>/.ssh/authorized_keys          # cole a linha da chave pública
chown <usuario>:<usuario> /home/<usuario>/.ssh/authorized_keys
chmod 600 /home/<usuario>/.ssh/authorized_keys
```

Teste **numa janela nova**, sem fechar a sessão de root: `ssh <usuario>@<IP>` e depois `sudo whoami` (deve responder `root`).

### 3.3 Endurecer o SSH

Só depois de o teste acima funcionar. Como root:

```bash
cat > /etc/ssh/sshd_config.d/10-endurecimento.conf <<'EOF'
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AuthenticationMethods publickey
MaxAuthTries 3
LoginGraceTime 30
X11Forwarding no
AllowUsers <usuario>
EOF
sshd -t && systemctl reload ssh
```

O arquivo começa com `10-` para valer antes do `50-cloud-init.conf` (no sshd, a primeira definição vence). Teste de novo numa janela nova antes de fechar a sessão atual. Também confira: `ssh root@<IP>` precisa ser **recusado**.

### 3.4 Firewall (UFW) e firewall da Hostinger

```bash
ufw default deny incoming
ufw default allow outgoing
ufw limit 22/tcp comment 'SSH com limite de conexoes'
ufw allow 80/tcp comment 'HTTP (redireciona para HTTPS)'
ufw allow 443/tcp comment 'HTTPS'
ufw allow 443/udp comment 'HTTP/3'
ufw enable
ufw status verbose
```

No hPanel, repita as mesmas regras no firewall da VPS (22, 80, 443 TCP; 443 UDP). São duas camadas: se uma falhar, a outra segura.

### 3.5 Fail2ban (SSH)

```bash
apt install -y fail2ban
cat > /etc/fail2ban/jail.d/sshd.local <<'EOF'
[sshd]
enabled = true
backend = systemd
maxretry = 4
findtime = 10m
bantime = 1h
bantime.increment = true
bantime.maxtime = 1w
EOF
systemctl enable --now fail2ban
fail2ban-client status sshd
```

### 3.6 Atualizações automáticas de segurança

```bash
apt install -y unattended-upgrades
dpkg-reconfigure -plow unattended-upgrades
cat > /etc/apt/apt.conf.d/52reinicio-automatico <<'EOF'
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "04:00";
EOF
```

Reinício às 04:00 (horário do servidor, UTC = 01:00 em Brasília), longe do expediente. Os contêineres voltam sozinhos (`restart: unless-stopped`).

### 3.7 Swap, horário e limites do Docker

Swap (se a VPS tiver até 4 GB de RAM):

```bash
fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
echo '/swapfile none swap sw 0 0' >> /etc/fstab
echo 'vm.swappiness=10' > /etc/sysctl.d/99-swap.conf && sysctl --system
```

Horário: o servidor fica em UTC (o sistema converte para o fuso da loja). Confira `timedatectl`: precisa mostrar `System clock synchronized: yes`.

### 3.8 Docker

Repositório oficial do Docker (confira antes se a versão do Ubuntu já é suportada em https://docs.docker.com/engine/install/ubuntu/):

```bash
apt install -y ca-certificates curl
install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "${UBUNTU_CODENAME:-$VERSION_CODENAME}") stable" > /etc/apt/sources.list.d/docker.list
apt update
apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

Se o repositório ainda não tiver a versão do Ubuntu, use o pacote da própria distribuição: `apt install -y docker.io docker-compose-v2`.

Configuração do daemon (limite de log, contêineres sobrevivem a reinício do daemon, sem novos privilégios por padrão):

```bash
cat > /etc/docker/daemon.json <<'EOF'
{
  "log-driver": "json-file",
  "log-opts": { "max-size": "10m", "max-file": "5" },
  "live-restore": true,
  "no-new-privileges": true,
  "userland-proxy": false
}
EOF
systemctl restart docker
docker info --format '{{.LoggingDriver}} {{.SecurityOptions}}'
```

---

## Etapa 4: preparar e migrar

### 4.1 DNS (hPanel, zona de familiamassas.cloud)

| Tipo | Nome | Valor | TTL |
|---|---|---|---|
| A | @ | IPv4 da VPS | 300 |
| A | www | IPv4 da VPS | 300 |
| AAAA | @ e www | IPv6 da VPS (só se a VPS tiver IPv6) | 300 |
| CAA | @ | `0 issue "letsencrypt.org"` | 3600 |

Confira de fora: `nslookup familiamassas.cloud` precisa responder o IP da VPS. O domínio ainda não é usado pelos clientes (eles usam o endereço da Render), então dá para apontar já.

### 4.2 Código e segredos

```bash
install -d -m 700 /srv/familiamassas/segredos /srv/backups/familiamassas /srv/borda
git clone https://github.com/joao-p-barbosa/familiamassas.git /srv/familiamassas/app
cp /srv/familiamassas/app/deploy/vps/segredos.exemplo/*.env /srv/familiamassas/segredos/
chmod 600 /srv/familiamassas/segredos/*.env
openssl rand -hex 32     # rode uma vez para cada senha/segredo novo
nano /srv/familiamassas/segredos/db.env
nano /srv/familiamassas/segredos/app.env
nano /srv/familiamassas/segredos/conector.env
```

- `APP_KEY`: a **mesma** da Render (painel da Render, Environment). Sem ela, o secret do iFood guardado no banco não abre.
- `APP_DB_PASSWORD` (db.env) é a senha que vai na `DATABASE_URL` do app.env e do conector.env.
- `CONECTOR_SEGREDO`: um valor novo, igual no app.env e no conector.env.

### 4.3 Borda (Caddy)

```bash
cp /srv/familiamassas/app/deploy/borda/compose.yaml /srv/familiamassas/app/deploy/borda/Caddyfile /srv/borda/
echo 'ACME_EMAIL=<seu-email>' > /srv/borda/.env && chmod 600 /srv/borda/.env
cd /srv/borda && docker compose up -d && docker compose logs --tail=50
```

O certificado sai sozinho quando o DNS já aponta para a VPS. `docker compose logs` mostra `certificate obtained successfully`.

### 4.4 Ensaio (sem tocar na produção)

O ensaio sobe a aplicação com uma cópia dos dados do Neon, **sem** conector e **sem** iFood, para conferir tudo enquanto a Render continua atendendo.

Use uma `APP_KEY` de ensaio (diferente da real) no app.env. Assim o secret do iFood não abre e nenhum polling roda por engano (o painel também dispara o polling). Deixe também `WHATSAPP_CANAL=` vazio e `WHATSAPP_SIMULAR=1`.

1. Versão do Postgres do Neon (o `pg_dump` precisa ser da mesma versão ou mais novo):

   ```bash
   read -rs NEON_URL    # cole a connection string DIRETA do Neon (sem "-pooler") e Enter; não aparece na tela nem no histórico
   docker run --rm -e NEON_URL postgres:18-alpine sh -c 'psql "$NEON_URL" -Atc "show server_version"'
   ```

   O Neon do projeto roda Postgres 18.7, por isso a imagem é `postgres:18-alpine` aqui e no `compose.yaml` (no 18, o volume monta em `/var/lib/postgresql`). Se o Neon for atualizado para uma versão acima da imagem, troque as duas antes de continuar.

2. Banco e cópia:

   ```bash
   cd /srv/familiamassas/app/deploy/vps
   docker compose up -d db && docker compose ps
   docker run --rm -e NEON_URL postgres:18-alpine sh -c 'pg_dump "$NEON_URL" -Fc --no-owner --no-privileges' > /srv/backups/familiamassas/neon-ensaio.dump
   docker compose exec -T db pg_restore -U postgres -d familiamassas --no-owner --role=familiamassas --exit-on-error < /srv/backups/familiamassas/neon-ensaio.dump
   ```

   Se o `pg_restore` parar num erro sobre o schema `public` ou sobre uma extensão do Neon, é diferença de ambiente, não de dados: rode de novo sem `--exit-on-error`, leia a lista de erros e confira que todas as tabelas vieram (`docker compose exec db psql -U postgres -d familiamassas -c '\dt'`). Resolver isso no ensaio é o motivo de o ensaio existir.

3. Aplicação sem conector e sem iFood:

   ```bash
   docker compose up -d --build php web
   docker compose ps && docker compose logs --tail=50 php web
   ```

4. Abra https://familiamassas.cloud e o painel; faça um pedido de teste e acompanhe. Rode os testes da Etapa 5.

### 4.5 Corte (janela combinada com a loja, fora do expediente)

Ordem obrigatória:

1. **Render deixa de atender**: no painel da Render, defina `MIGRADO_PARA=https://familiamassas.cloud` e **apague** `WHATSAPP_CANAL`, depois salve (a Render publica de novo). A partir daí a Render redireciona tudo para o domínio novo, o polling do iFood dela para, e o conector não sobe. Confira: `curl -sI https://familia-massas.onrender.com/` responde `301` com `location: https://familiamassas.cloud/`.
2. **Cópia final do Neon** (agora ninguém mais escreve nele):

   ```bash
   cd /srv/familiamassas/app/deploy/vps
   docker compose stop php web
   docker compose exec -T db psql -U postgres -c "DROP DATABASE familiamassas WITH (FORCE)" -c "CREATE DATABASE familiamassas OWNER familiamassas ENCODING 'UTF8' TEMPLATE template0"
   read -rs NEON_URL
   docker run --rm -e NEON_URL postgres:18-alpine sh -c 'pg_dump "$NEON_URL" -Fc --no-owner --no-privileges' > /srv/backups/familiamassas/neon-corte.dump
   docker compose exec -T db pg_restore -U postgres -d familiamassas --no-owner --role=familiamassas --exit-on-error < /srv/backups/familiamassas/neon-corte.dump
   ```

3. **Segredos reais** no app.env: a `APP_KEY` verdadeira, `WHATSAPP_CANAL=qr`, apague `WHATSAPP_SIMULAR`.
4. **Tudo no ar**: `docker compose up -d --build` e `docker compose ps` (os 5 serviços `running`/`healthy`).
5. **WhatsApp**: tela WhatsApp do painel precisa mostrar "conectado" sem pedir QR (o pareamento veio no banco). Se pedir QR, escaneie com o celular da loja.
6. **iFood**: tela iFood mostra a loja conectada; `docker compose logs -f ifood` sem erros.
7. **Impressora**: no painel, tela Impressora, gere o instalador de novo (já com o endereço novo) e rode no computador da loja.
8. **Textos do bot** que citam `onrender.com`: já trocados para `https://familiamassas.cloud` no código (`WhatsApp::AVISO_CARDAPIO_WEB`, em 04/12/2026); os links antigos continuam funcionando pelo redirecionamento.
9. Guarde o Neon por 7 dias, sem apagar, como plano B.

**Rollback** (se algo grave aparecer nas primeiras horas): na VPS `docker compose stop conector ifood php web`; na Render apague `MIGRADO_PARA` e volte `WHATSAPP_CANAL=qr`. Pedidos feitos na VPS depois do corte ficam só no banco da VPS: anote-os ou copie de volta (`pg_dump` da VPS e `pg_restore` no Neon) antes de reabrir a loja na Render.

### 4.6 Backup diário

No **seu computador**, gere o par de chaves do `age` (`winget install FiloSottile.age`, depois `age-keygen -o familiamassas-backup.key`). Guarde o arquivo `.key` fora da VPS (gerenciador de senhas ou pendrive). A linha `Public key: age1...` vai para a VPS:

```bash
apt install -y age
echo 'BACKUP_AGE_DESTINATARIO=age1...' > /srv/familiamassas/segredos/backup.env && chmod 600 /srv/familiamassas/segredos/backup.env
install -m 700 /srv/familiamassas/app/deploy/vps/backup.sh /usr/local/sbin/familiamassas-backup
cat > /etc/systemd/system/familiamassas-backup.service <<'EOF'
[Unit]
Description=Backup do banco da Familia Massas
After=docker.service
[Service]
Type=oneshot
ExecStart=/usr/local/sbin/familiamassas-backup
EOF
cat > /etc/systemd/system/familiamassas-backup.timer <<'EOF'
[Unit]
Description=Backup diario do banco da Familia Massas
[Timer]
OnCalendar=*-*-* 05:30:00
Persistent=true
RandomizedDelaySec=10m
[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload && systemctl enable --now familiamassas-backup.timer
systemctl start familiamassas-backup.service && journalctl -u familiamassas-backup.service --no-pager | tail -5
```

Cópia fora da VPS (recomendado): configure o `rclone` para um armazenamento (Google Drive, Backblaze B2...) e acrescente `BACKUP_RCLONE_DESTINO=remoto:pasta` no `backup.env`. Ative também os backups/snapshots automáticos da Hostinger.

### Restaurar um backup

```bash
# no seu computador: decifre e envie o dump para a VPS (a chave privada nunca vai para a VPS)
age -d -i familiamassas-backup.key familiamassas-AAAAMMDD-HHMMSS.dump.age > restaurar.dump
scp restaurar.dump <usuario>@<IP>:/tmp/
# na VPS: restaurar num banco de teste primeiro
sudo docker compose -f /srv/familiamassas/app/deploy/vps/compose.yaml exec -T db createdb -U postgres -O familiamassas teste_restauracao
sudo docker compose -f /srv/familiamassas/app/deploy/vps/compose.yaml exec -T db pg_restore -U postgres -d teste_restauracao --no-owner --role=familiamassas < /tmp/restaurar.dump
shred -u /tmp/restaurar.dump
```

Teste a restauração uma vez por mês. Backup que nunca foi restaurado não é backup.

### Atualizar a aplicação

```bash
cd /srv/familiamassas/app && sudo git pull
cd deploy/vps && sudo TAG=$(sudo git rev-parse --short HEAD) docker compose up -d --build
```

O `sudo` dentro do `$( )` é necessário: o repositório é do root e, sem ele, o Git recusa ler ("dubious ownership"), o `TAG` fica vazio e a imagem sai só como `:atual` (sem a tag do commit, o rollback abaixo não acha a versão). Rode dentro do `tmux` (`tmux new -s deploy`; se a conexão cair, `tmux attach -t deploy`): uma queda do SSH no meio do build mata o comando.

Voltar para a versão anterior: `sudo TAG=<commit-anterior> docker compose up -d` (a imagem antiga continua na máquina). Limpeza ocasional: `sudo docker image prune`.

**Pelo GitHub Actions** (`.github/workflows/deploy.yml`): todo push na `main` passa antes pelo portão (D160). O portão roda o `php -l` de todo PHP, as suítes de regras e integrações no PHP 8.3 da produção, e os testes em JS e do conector. Se algo falhar, o deploy nem começa. A publicação também precisa dos segredos `VPS_HOST`, `VPS_SSH_KEY` e `VPS_HOST_KEY`. **Publicação à mão** (com os comandos acima): rode antes os mesmos testes no seu computador (`php tests/regras.php`, `php tests/integracoes.php`).

---

## Etapa 5: validação

De fora da VPS (seu computador):

```bash
curl -sI http://familiamassas.cloud | head -3                 # 308 para https
curl -sI https://familiamassas.cloud | grep -iE "strict-transport|x-frame|x-content|content-security|referrer|server"
curl -s -o /dev/null -w "%{http_code}\n" https://familiamassas.cloud/.env            # 404
curl -s -o /dev/null -w "%{http_code}\n" https://familiamassas.cloud/index.php       # 404
curl -s -o /dev/null -w "%{http_code}\n" https://familiamassas.cloud/src/bootstrap.php  # 404
curl -s -o /dev/null -w "%{http_code}\n" https://familiamassas.cloud/cron/ifood      # 404
```

No PowerShell, portas que **não** podem responder: `Test-NetConnection familiamassas.cloud -Port 5432` e `-Port 3001` (`TcpTestSucceeded: False`).

Rate limit do login (deve aparecer `429` depois de alguns pedidos):

```bash
for i in $(seq 1 20); do curl -s -o /dev/null -w "%{http_code} " -X POST https://familiamassas.cloud/api/admin/login; done; echo
```

Ferramentas externas: https://www.ssllabs.com/ssltest/ (meta: A ou A+) e https://securityheaders.com.

CSP: já vale de verdade desde a D164 e vem do PHP (`Resposta::CSP`), não do Nginx. Depois de atualizar, confira que o cabeçalho chega: `curl -sI https://familiamassas.cloud | grep -i content-security`. Se uma tela parar de mostrar uma cor ou um estilo, abra o console do navegador (F12): o aviso "Refused to apply inline style" diz o que foi barrado. A correção é tirar o `style="..."` (classe no CSS ou `data-fundo` / `data-largura`), nunca liberar `unsafe-inline`.

HSTS: já está em 1 ano (`max-age=31536000; includeSubDomains`, D160). Para levar o `Caddyfile` do repositório para a VPS: `sudo cp /srv/familiamassas/app/deploy/borda/Caddyfile /srv/borda/ && cd /srv/borda && sudo docker compose restart`. O deploy não faz isso sozinho, porque a borda fica fora do repositório. Confira com `curl -sI https://familiamassas.cloud | grep -i strict`. Atenção: o navegador guarda a regra por 1 ano, então todo subdomínio novo de familiamassas.cloud precisa nascer com HTTPS.

## Monitoramento

- **Disponibilidade**: monitor externo gratuito (UptimeRobot ou Better Stack) em `https://familiamassas.cloud/api/cardapio`, a cada 5 min, com alerta por e-mail/Telegram.
- **Logs**: `sudo docker compose logs -f <serviço>` (aplicação), `sudo docker compose -f /srv/borda/compose.yaml logs caddy` (acessos, em JSON), `journalctl -u ssh` (SSH), `sudo fail2ban-client status sshd` (bloqueios).
- **Recursos**: `sudo docker stats --no-stream`, `free -h`, `df -h`.
- **Backup**: `systemctl list-timers familiamassas-backup.timer` e `ls -lh /srv/backups/familiamassas`.
