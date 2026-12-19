# syntax=docker/dockerfile:1
# Imagens da Família Massas na VPS (docs/VPS.md). Contexto do build: a raiz do repositório.
#   php       PHP-FPM com o código (também roda o polling do iFood, com outro comando)
#   web       Nginx sem root: arquivos de /public, rate limit, cabeçalhos e o resto para o PHP
#   conector  Node do WhatsApp por QR code (Baileys)
# Só entram na imagem as pastas que o servidor usa: nada de tests/, docs/, .env ou .git.

# ---------- PHP-FPM ----------
FROM php:8.3-fpm-bookworm AS php
# pdo_pgsql precisa da libpq para compilar (libpq-dev) e para rodar (libpq5, que fica).
# gd regrava as fotos enviadas (D163): compila com as -dev e roda com libpng16, libjpeg62 e libwebp7, que ficam.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq5 libpq-dev libpng16-16 libpng-dev libjpeg62-turbo libjpeg62-turbo-dev libwebp7 libwebp-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install pdo_pgsql opcache gd \
 && apt-get purge -y libpq-dev libpng-dev libjpeg62-turbo-dev libwebp-dev && apt-get autoremove -y \
 && rm -rf /var/lib/apt/lists/* \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && rm -f /usr/local/etc/php-fpm.d/zz-docker.conf
COPY deploy/vps/php/php.ini $PHP_INI_DIR/conf.d/zz-familiamassas.ini
COPY deploy/vps/php/fpm.conf /usr/local/etc/php-fpm.d/zz-familiamassas.conf
WORKDIR /var/www
# Código do root e só leitura para o www-data: um invasor no PHP não reescreve o sistema.
COPY src ./src
COPY config ./config
COPY database ./database
COPY bin ./bin
COPY public ./public
COPY impressora ./impressora
EXPOSE 9000

# ---------- Nginx ----------
# O Nginx só entrega arquivos estáticos: o index.php e os .htaccess ficam de fora da imagem dele. Assim, nem um erro de
# configuração consegue servir código PHP como texto (o PHP roda no contêiner "php", que tem o seu próprio /public).
FROM alpine:3 AS estaticos
COPY public /public
RUN rm -f /public/index.php /public/.htaccess /public/uploads/.htaccess \
 && find /public -name '*.php' -delete

FROM nginxinc/nginx-unprivileged:stable-alpine AS web
COPY deploy/vps/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=estaticos /public /var/www/public
EXPOSE 8080

# ---------- Conector do WhatsApp ----------
# A imagem completa do Node instala as dependências (o Baileys baixa a libsignal do GitHub e precisa do git);
# a que roda é a slim, só com o resultado. O package-lock.json fixa as versões.
FROM node:22-bookworm AS conector-deps
WORKDIR /build
COPY conector/package.json conector/package-lock.json ./
RUN npm ci --omit=dev

FROM node:22-bookworm-slim AS conector
ENV NODE_ENV=production
WORKDIR /app
COPY --from=conector-deps /build/node_modules ./node_modules
# Os arquivos do conector entram um a um: todo arquivo novo que o index.js carrega (require('./...')) precisa entrar nesta lista,
# senão o contêiner cai ao subir com "Cannot find module". Os *.test.js ficam de fora de propósito.
COPY conector/package.json conector/index.js conector/servidor.js conector/util.js conector/equipe.js conector/silencio.js conector/entrada.js conector/auth-pg.js conector/sessao-equipe.js ./
USER node
CMD ["node", "index.js"]
