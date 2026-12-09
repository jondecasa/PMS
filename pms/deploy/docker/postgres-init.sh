#!/bin/bash
# Se ejecuta una sola vez, al crear el volumen de PostgreSQL (como superusuario).
#
# - Rol "pms" de la aplicación SIN superusuario ni BYPASSRLS: si no, el
#   aislamiento entre clientes (RLS) no se aplicaría.
# - Bases "pms" (celda) y "pms_directory" (directorio global).
# - btree_gist en la celda: impide reservas solapadas; crearla exige superusuario.
set -euo pipefail

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres \
  -v app_password="$APP_DB_PASSWORD" <<'EOSQL'
CREATE ROLE pms LOGIN PASSWORD :'app_password' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
CREATE DATABASE pms OWNER pms ENCODING 'UTF8' TEMPLATE template0;
CREATE DATABASE pms_directory OWNER pms ENCODING 'UTF8' TEMPLATE template0;
EOSQL

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname pms -c 'CREATE EXTENSION IF NOT EXISTS btree_gist;'
