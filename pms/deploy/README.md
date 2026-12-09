# Despliegue en pre-producción

> **Con Docker** (la forma más sencilla, en cualquier Linux con Docker, sin
> instalar PHP, Node ni PostgreSQL): [docker/README.md](docker/README.md).
> Lo que sigue es el montaje clásico con Forge o Ploi.

Entorno de demostración conectado a GitHub: cada push a la rama `pre` pasa los
tests en GitHub Actions y, si todo va bien, despliega solo.

```
push a pre ──► GitHub Actions (tests SQLite + PostgreSQL, tipos, build, traducciones)
                   │ todo en verde
                   ▼
              webhook de Forge/Ploi ──► git pull + deploy/deploy.sh en el servidor
```

## 1. Servidor

Un VPS (Hetzner, DigitalOcean, OVH…) gestionado con **Laravel Forge** o **Ploi**,
con PHP 8.2+ (extensiones `pdo_pgsql`, `bcmath`, `gd`, `zip`, `mbstring`),
Composer, Node 20+, Nginx y PostgreSQL 15+.

Crea el sitio apuntando al repositorio, rama `pre`, con la carpeta web en
`pms/public`. **Desactiva el despliegue automático de Forge/Ploi**: lo lanza
GitHub Actions solo cuando los tests pasan.

## 2. Base de datos

Como superusuario de PostgreSQL (`sudo -u postgres psql`):

```sql
CREATE ROLE pms LOGIN PASSWORD 'cambia-esto' NOSUPERUSER NOBYPASSRLS;
CREATE DATABASE pms OWNER pms;
CREATE DATABASE pms_directory OWNER pms;
\c pms
CREATE EXTENSION btree_gist;   -- impide reservas solapadas; requiere superusuario
```

El rol de la aplicación no puede ser superusuario ni tener `BYPASSRLS`: si no,
el aislamiento entre clientes (RLS) no se aplica.

## 3. Dominio y SSL comodín

Cada cliente entra por su subdominio (`olivar.pre.tudominio.com`), así que:

- DNS: registros `A` para `pre.tudominio.com` y `*.pre.tudominio.com`.
- SSL: certificado comodín de Let's Encrypt (validación por DNS; Forge y Ploi
  lo hacen con la API de tu proveedor de DNS).
- Nginx: `server_name pre.tudominio.com *.pre.tudominio.com;`

## 4. `.env`

```bash
cd pms
cp .env.pre.example .env       # y rellena lo marcado con <<>>
php artisan key:generate
php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"   # TENANT_MASTER_KEY
php -r "echo bin2hex(random_bytes(32)).PHP_EOL;"                    # CELL_INTERNAL_TOKEN
```

Guarda `TENANT_MASTER_KEY` en un gestor de contraseñas: si se pierde, los
documentos de los huéspedes ya no se pueden leer.

## 5. Primer despliegue

```bash
bash deploy/deploy.sh --primera-vez     # migra, crea los datos base y las cuentas demo
```

## 6. Cola y cron (imprescindibles)

Sin ellos la aplicación parece ir bien, pero el parte de viajeros, Verifactu,
los correos y la sincronización con Channex se quedan pendientes.

- **Cola** (daemon en Forge/Ploi, o Supervisor):
  `php /ruta/pms/artisan queue:work --sleep=3 --tries=3 --max-time=3600`
- **Cron** (scheduler en Forge/Ploi, o `crontab -e` del usuario web):
  `* * * * * php /ruta/pms/artisan schedule:run >> /dev/null 2>&1`

## 7. Despliegues siguientes

En Forge/Ploi, deploy script:

```bash
cd $FORGE_SITE_PATH/pms
git pull origin $FORGE_SITE_BRANCH
bash deploy/deploy.sh
```

Copia la URL del **deploy webhook** del sitio y guárdala en GitHub:
*Settings → Secrets and variables → Actions → New repository secret*,
nombre `DEPLOY_HOOK_URL`. A partir de ahí:

```bash
git push origin main:pre      # publica en pre-producción lo que hay en main
```

Si falta el secreto, el workflow avisa y no despliega.

## 8. Comprobar

- `https://pre.tudominio.com` → «Entrar» lleva al subdominio del cliente.
- Cuentas demo: las del seeder (contraseña `password`). No metas datos reales.
- `php artisan queue:failed` vacío y `storage/logs/` sin errores.
- `php artisan schedule:list` muestra las tareas.
- Para dejar la demo como nueva: botón «Reiniciar demo» o `php artisan demo:reset`.
