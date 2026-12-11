# Crea en el PostgreSQL local el rol de la aplicación y las bases de datos.
#
#   powershell -ExecutionPolicy Bypass -File scripts\pg-setup.ps1
#
# - Lee PG_SUPERUSER_PASSWORD de .env (solo para este paso).
# - Crea el rol "pms" SIN superusuario ni BYPASSRLS: así RLS se aplica de verdad.
# - Crea las bases pms (celda), pms_directory (directorio) y pms_test y pms_directory_test (pruebas).
# - Escribe DB_* y DIRECTORY_DB_* en .env.
#
# En producción se usan dos roles: uno propietario para migraciones y otro
# solo con SELECT/INSERT/UPDATE/DELETE para la aplicación.

param(
    [string]$PgBin = 'C:\Program Files\PostgreSQL\18\bin',
    [int]$Port = 5433
)

$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$envFile = Join-Path $root '.env'
$envText = Get-Content $envFile -Raw

if ($envText -notmatch '(?m)^PG_SUPERUSER_PASSWORD=(.+)$') { throw 'Falta PG_SUPERUSER_PASSWORD en .env' }
$env:PGPASSWORD = $Matches[1].Trim()
$psql = Join-Path $PgBin 'psql.exe'

function Invoke-Sql([string]$sql, [string]$db = 'postgres') {
    & $psql -h 127.0.0.1 -p $Port -U postgres -d $db -v ON_ERROR_STOP=1 -tAc $sql
    if ($LASTEXITCODE -ne 0) { throw "Fallo SQL: $sql" }
}

# Contraseña del rol de la aplicación: se reutiliza si ya existe en .env.
if ($envText -match '(?m)^PMS_DB_PASSWORD=(.+)$') {
    $appPw = $Matches[1].Trim()
} else {
    $appPw = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 24 | ForEach-Object { [char]$_ })
}

$exists = Invoke-Sql "select 1 from pg_roles where rolname = 'pms'"
if ($exists -ne '1') {
    Invoke-Sql "create role pms login password '$appPw' nosuperuser nobypassrls nocreaterole nocreatedb"
} else {
    Invoke-Sql "alter role pms with login password '$appPw' nosuperuser nobypassrls"
}

foreach ($db in 'pms', 'pms_directory', 'pms_test', 'pms_directory_test') {
    if ((Invoke-Sql "select 1 from pg_database where datname = '$db'") -ne '1') {
        Invoke-Sql "create database $db owner pms encoding 'UTF8' template template0"
    }
}

# Escribe la configuración en .env (reemplaza o añade cada clave).
$settings = [ordered]@{
    'DB_CONNECTION' = 'pgsql'
    'DB_HOST' = '127.0.0.1'
    'DB_PORT' = "$Port"
    'DB_DATABASE' = 'pms'
    'DB_USERNAME' = 'pms'
    'DB_PASSWORD' = $appPw
    'PMS_DB_PASSWORD' = $appPw
    'DIRECTORY_DB_DRIVER' = 'pgsql'
    'DIRECTORY_DB_HOST' = '127.0.0.1'
    'DIRECTORY_DB_PORT' = "$Port"
    'DIRECTORY_DB_DATABASE' = 'pms_directory'
    'DIRECTORY_DB_USERNAME' = 'pms'
    'DIRECTORY_DB_PASSWORD' = $appPw
}
$lines = [System.Collections.Generic.List[string]](Get-Content $envFile)
foreach ($k in $settings.Keys) {
    $line = "$k=$($settings[$k])"
    $i = $lines.FindIndex([Predicate[string]] { param($l) $l -match "^#?\s*$k=" })
    if ($i -ge 0) { $lines[$i] = $line } else { $lines.Add($line) }
}
# UTF-8 sin BOM: con BOM, la aplicación no reconocería la primera variable.
[System.IO.File]::WriteAllLines($envFile, $lines, (New-Object System.Text.UTF8Encoding $false))

Write-Host "Listo: rol pms (sin superusuario ni BYPASSRLS) y bases pms, pms_directory, pms_test, pms_directory_test en el puerto $Port."
