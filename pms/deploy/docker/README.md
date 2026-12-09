# Kaku con Docker (pre-producción en la máquina de producción)

Todo Kaku en cuatro contenedores, con un solo `docker compose`:

| Contenedor | Qué hace |
|---|---|
| `db` | PostgreSQL 18, con el rol `pms` sin superusuario (RLS activo) y `btree_gist` |
| `app` | La web: FrankenPHP (Caddy + PHP 8.3) con **HTTPS automático** de Let's Encrypt. Al arrancar, migra la base de datos |
| `worker` | La cola: parte de viajeros, Verifactu, correos, Channex… |
| `scheduler` | Las tareas programadas (lo que en un servidor normal hace el cron) |

Los datos viven en volúmenes de Docker y sobreviven a cada despliegue:
`pgdata` (base de datos), `storage` (fotos, documentos, logs) y `caddy_data` (certificados).

## 1. Requisitos de la máquina

- Linux con **Docker** y el plugin **compose** (`docker compose version`).
  En Ubuntu/Debian: `curl -fsSL https://get.docker.com | sh`.
- Puertos **80 y 443** libres y abiertos en el firewall.
- 2 GB de RAM como mínimo (4 GB recomendados) y 10 GB de disco.

## 2. DNS

Cada cliente entra por su subdominio (`olivar.pre.tudominio.com`). En tu proveedor de DNS, dos registros `A` hacia la IP de la máquina:

```
pre.tudominio.com      A   <IP>
*.pre.tudominio.com    A   <IP>
```

No hace falta certificado comodín. Kaku pide uno a Let's Encrypt por cada subdominio la primera vez que alguien entra, y solo si es el dominio central o el de un cliente que existe (lo comprueba `/_tls/permitido`). La primera visita a cada subdominio tarda unos segundos más.

## 3. Código y `.env`

```bash
git clone https://github.com/jondecasa/PMS.git kaku
cd kaku/pms
cp deploy/docker/env.example .env
nano .env        # rellena lo marcado con <<>>
```

Las claves se generan así (contraseñas solo con letras y números):

```bash
echo "base64:$(openssl rand -base64 32)"   # APP_KEY
echo "base64:$(openssl rand -base64 32)"   # TENANT_MASTER_KEY
openssl rand -hex 32                        # CELL_INTERNAL_TOKEN
openssl rand -hex 20                        # POSTGRES_PASSWORD
openssl rand -hex 20                        # DB_PASSWORD (y DIRECTORY_DB_PASSWORD, la misma)
```

**Guarda `TENANT_MASTER_KEY` en un gestor de contraseñas:** si se pierde, los documentos de los huéspedes ya no se pueden leer.

## 4. Arrancar

```bash
docker compose -f docker-compose.pre.yml up -d --build
docker compose -f docker-compose.pre.yml run --rm app primera-vez   # solo la primera vez: datos base y cuentas demo
```

La primera construcción tarda unos minutos (instala PHP, Composer y Node dentro de la imagen; en la máquina no hace falta nada de eso).

Abre `https://pre.tudominio.com`. Las cuentas demo son `olivar` y `hostal-mar` (contraseña `password`).

## 5. Actualizar

```bash
cd kaku/pms
git pull
docker compose -f docker-compose.pre.yml up -d --build
```

Al arrancar, la web aplica las migraciones nuevas; la cola y el planificador esperan a que termine. Los datos no se tocan.

## 6. Día a día

```bash
docker compose -f docker-compose.pre.yml ps                           # estado
docker compose -f docker-compose.pre.yml logs -f app                  # logs de la web (worker, scheduler, db…)
docker compose -f docker-compose.pre.yml exec app php artisan tinker  # consola de Laravel
docker compose -f docker-compose.pre.yml exec app php artisan demo:reset
docker compose -f docker-compose.pre.yml exec app php artisan queue:failed
docker compose -f docker-compose.pre.yml exec app tail -f storage/logs/laravel-$(date +%F).log
```

Copia de seguridad de la base de datos:

```bash
docker compose -f docker-compose.pre.yml exec -T db pg_dumpall -U postgres | gzip > kaku-$(date +%F).sql.gz
```

## 7. Probarlo en tu ordenador (Docker Desktop)

Sin dominio ni HTTPS, en `http://pre.localhost:8088` (los navegadores resuelven `*.localhost` solos). Usa otro fichero de entorno para no pisar el `.env` de desarrollo:

```bash
cp deploy/docker/env.example ../kaku-local.env
```

En `../kaku-local.env`, además de las claves del paso 3:

```
CENTRAL_DOMAIN=pre.localhost
APP_URL=http://pre.localhost:8088
TLS_MODE=proxy
HTTP_PORT=8088
HTTPS_PORT=8443
SESSION_SECURE_COOKIE=false
KAKU_ENV_FILE=../kaku-local.env
```

```bash
docker compose --env-file ../kaku-local.env -f docker-compose.pre.yml up -d --build
docker compose --env-file ../kaku-local.env -f docker-compose.pre.yml run --rm app primera-vez
```

Entra en `http://olivar.pre.localhost:8088` con `recepcion@olivar.test` / `password`. Para borrarlo todo, datos incluidos: `docker compose --env-file ../kaku-local.env -f docker-compose.pre.yml down -v`.

## 8. Si delante ya hay otro proxy

Si la máquina ya tiene un Nginx, Traefik o un túnel de Cloudflare que pone el HTTPS, Kaku no debe pedir certificados. En el `.env`:

```
TLS_MODE=proxy
HTTP_PORT=8080          # el puerto al que apuntará tu proxy
TRUSTED_PROXIES=*       # o la IP del proxy
```

El proxy debe reenviar el dominio central y `*.dominio` conservando la cabecera `Host` y enviando `X-Forwarded-Proto`.

## 9. Antes de pasar a producción de verdad

Esto es pre-producción: todas las integraciones están en **modo simulado** y los correos van al log. Para producción:

- `DEMO_RESET=false` y sin cuentas demo.
- Las integraciones reales (Stripe, Channex, AEAT/TicketBAI, SES.Hospedajes) y un SMTP de verdad.
- Copias de seguridad automáticas de la base de datos y del volumen `storage`, fuera de la máquina.
- Revisa los requisitos de producción del [README principal](../../README.md#requisitos-de-producción): PgBouncer en modo `session` si lo usas, y la clave maestra en un KMS.
