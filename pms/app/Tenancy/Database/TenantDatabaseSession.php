<?php

namespace App\Tenancy\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Comunica el cliente activo a PostgreSQL para que lo apliquen las políticas
 * de seguridad a nivel de fila (RLS). En otros motores no hace nada.
 *
 * Importante: usa variables de sesión. Con PgBouncer hay que usar el modo
 * "session" (no "transaction"), o las variables se mezclarían entre clientes.
 */
class TenantDatabaseSession
{
    public function __construct(private DatabaseManager $db) {}

    public function apply(?string $tenantId): void
    {
        $this->applyOn($this->db->connection(), $tenantId);
    }

    public function applyOn(Connection $conn, ?string $tenantId): void
    {
        if ($conn->getDriverName() !== 'pgsql' || $conn->getName() !== config('database.default')) {
            return;
        }

        $conn->select('select set_config(?, ?, false)', [config('tenancy.pg_setting'), $tenantId ?? '']);
    }
}
