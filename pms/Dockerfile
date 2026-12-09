# syntax=docker/dockerfile:1
#
# Imagen de Kaku PMS (pre-producción y producción). Una sola imagen para los
# tres procesos: web (FrankenPHP: Caddy + PHP, con HTTPS automático), cola y
# planificador. Ver deploy/docker/README.md.
#
#   docker compose -f docker-compose.pre.yml build

# --- 1. Frontend: React + Vite y los ficheros del OCR ---------------------------
FROM node:24-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

# --- 2. Dependencias PHP (sin las de desarrollo) --------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

# --- 3. Imagen final -----------------------------------------------------------
FROM dunglas/frankenphp:1-php8.3-bookworm

RUN install-php-extensions pdo_pgsql pgsql bcmath gd zip intl gmp opcache pcntl exif \
 && apt-get update && apt-get install -y --no-install-recommends postgresql-client \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
COPY --from=assets /app/public/ocr ./public/ocr
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/zz-kaku.ini
COPY deploy/docker/Caddyfile deploy/docker/Caddyfile.http /etc/kaku/
COPY deploy/docker/entrypoint.sh /usr/local/bin/kaku

RUN chmod +x /usr/local/bin/kaku \
 && rm -f bootstrap/cache/*.php \
 && php artisan package:discover --ansi

# Certificados de Let's Encrypt y estado de Caddy (montar como volúmenes).
ENV XDG_DATA_HOME=/data XDG_CONFIG_HOME=/config

EXPOSE 80 443 443/udp
ENTRYPOINT ["kaku"]
CMD ["web"]
