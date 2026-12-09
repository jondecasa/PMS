#!/usr/bin/env bash
# Despliegue del PMS en un servidor (pre-producción o producción).
#
# Uso, desde la carpeta pms/ del servidor:
#   bash deploy/deploy.sh                 # despliegue normal (tras cada push)
#   bash deploy/deploy.sh --primera-vez   # además: datos base y cuentas demo
#
# En Forge/Ploi, pega en el "deploy script":
#   cd /home/forge/pre.tudominio.com/pms && git pull origin $FORGE_SITE_BRANCH && bash deploy/deploy.sh
#
# Requisitos: PHP 8.2+, Composer, Node 20+, PostgreSQL 15+ y un .env completo
# (ver .env.pre.example). La cola (queue:work) y el cron (schedule:run) van
# aparte: ver deploy/README.md.
set -euo pipefail

cd "$(dirname "$0")/.."

PRIMERA_VEZ=false
[[ "${1:-}" == "--primera-vez" ]] && PRIMERA_VEZ=true

paso() { printf '\n\033[1;34m==> %s\033[0m\n' "$1"; }

[[ -f .env ]] || { echo "Falta el fichero .env (copia .env.pre.example y rellénalo)." >&2; exit 1; }
grep -q '^APP_KEY=base64:' .env || { echo "APP_KEY vacío: ejecuta 'php artisan key:generate' una vez." >&2; exit 1; }
grep -q '^TENANT_MASTER_KEY=base64:' .env || { echo "TENANT_MASTER_KEY vacío (ver .env.pre.example)." >&2; exit 1; }

paso "Dependencias PHP"
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

paso "Frontend"
npm ci --no-audit --no-fund
npm run build

paso "Base de datos"
php artisan directory:migrate --no-interaction
php artisan migrate --force

if $PRIMERA_VEZ; then
  paso "Datos base y cuentas demo"
  php artisan db:seed --force
  php artisan demo:reset
fi

paso "Cachés"
php artisan storage:link 2>/dev/null || true
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

paso "Reiniciar la cola"
php artisan queue:restart

paso "Listo"
php artisan about --only=environment
