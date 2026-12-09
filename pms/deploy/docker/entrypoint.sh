#!/bin/sh
# Arranque del contenedor de Kaku. El mismo script para los tres procesos:
#
#   kaku web         servidor web (migra la base de datos al arrancar)
#   kaku worker      cola: parte de viajeros, Verifactu, correos, Channex…
#   kaku scheduler   tareas programadas (equivale al cron "schedule:run")
#   kaku primera-vez datos base y cuentas demo (una sola vez, a mano)
#   kaku <comando>   cualquier otro comando (p. ej. "php artisan tinker")
set -eu
cd /app

paso() { printf '\033[1;34m==> %s\033[0m\n' "$1"; }

# storage/ es un volumen: la primera vez llega vacío.
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs bootstrap/cache

comprobar_env() {
  for v in APP_KEY TENANT_MASTER_KEY DB_PASSWORD CENTRAL_DOMAIN; do
    eval "valor=\${$v:-}"
    if [ -z "$valor" ]; then
      echo "Falta $v en el .env (ver deploy/docker/env.example)." >&2
      exit 1
    fi
    case "$valor" in
      *'<<'*|*'>>'*) echo "$v aún tiene el texto de ejemplo <<...>>: rellénalo en el .env." >&2; exit 1 ;;
    esac
  done
  # Las claves de cifrado: base64: + 32 bytes (si no, «Unsupported cipher or incorrect key length»).
  for v in APP_KEY TENANT_MASTER_KEY; do
    eval "valor=\${$v:-}"
    bytes=$(printf '%s' "${valor#base64:}" | base64 -d 2>/dev/null | wc -c)
    case "$valor" in
      base64:*) [ "$bytes" -eq 32 ] && continue ;;
    esac
    echo "$v no es válida: debe ser base64: seguido de 32 bytes. Genera una con: echo \"base64:\$(openssl rand -base64 32)\"" >&2
    exit 1
  done
  # Un APP_URL mal escrito acaba en «Invalid URI: Host is malformed» en cada comando.
  if ! printf '%s' "${APP_URL:-}" | grep -Eq '^https?://[A-Za-z0-9.-]+(:[0-9]+)?/?$'; then
    echo "APP_URL no es válido: «${APP_URL:-}». Debe ser p. ej. https://${CENTRAL_DOMAIN} (sin <<>>, espacios ni comillas)." >&2
    exit 1
  fi
}

esperar_bd() {
  i=0
  until pg_isready -q -h "${DB_HOST:-db}" -p "${DB_PORT:-5432}" -U "${DB_USERNAME:-pms}"; do
    i=$((i + 1))
    [ "$i" -gt 60 ] && { echo "La base de datos no responde." >&2; exit 1; }
    sleep 1
  done
}

cachear() {
  php artisan optimize:clear >/dev/null
  php artisan config:cache >/dev/null
  php artisan route:cache >/dev/null
  php artisan view:cache >/dev/null
  php artisan event:cache >/dev/null
}

rol="${1:-web}"
case "$rol" in
  web)
    comprobar_env
    esperar_bd
    if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
      paso "Migraciones"
      php artisan directory:migrate --no-interaction
      php artisan migrate --force --no-interaction
    fi
    php artisan storage:link >/dev/null 2>&1 || true
    cachear
    paso "Kaku en marcha (${TLS_MODE:-auto})"
    if [ "${TLS_MODE:-auto}" = "proxy" ]; then
      exec frankenphp run --config /etc/kaku/Caddyfile.http
    fi
    exec frankenphp run --config /etc/kaku/Caddyfile
    ;;
  worker)
    comprobar_env
    esperar_bd
    cachear
    exec php artisan queue:work --sleep=3 --tries=3 --max-time=3600
    ;;
  scheduler)
    comprobar_env
    esperar_bd
    cachear
    exec php artisan schedule:work
    ;;
  primera-vez)
    comprobar_env
    esperar_bd
    paso "Datos base y cuentas demo"
    php artisan db:seed --force
    php artisan demo:reset
    ;;
  *)
    exec "$@"
    ;;
esac
