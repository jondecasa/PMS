<?php

namespace App\Tenancy;

use App\Tenancy\Database\TenantDatabaseSession;
use App\Tenancy\Exceptions\TenantContextMissing;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Context;

/**
 * El cliente activo en esta petición, comando o trabajo en cola.
 *
 * Es la única fuente de verdad: los scopes de Eloquent, la sesión de
 * PostgreSQL (RLS), la caché, el almacenamiento, los logs y las colas leen
 * de aquí. Si no hay cliente activo, el acceso a datos de cliente falla.
 */
class TenantContext
{
    private ?Tenant $tenant = null;

    public function __construct(private TenantDatabaseSession $db) {}

    public function current(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?string
    {
        return $this->tenant?->id;
    }

    public function check(): bool
    {
        return $this->tenant !== null;
    }

    public function require(string $what = 'datos de cliente'): Tenant
    {
        return $this->tenant ?? throw TenantContextMissing::for($what);
    }

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
        $this->db->apply($tenant->id);

        // Viaja automáticamente a los trabajos en cola y aparece en los logs.
        Context::add('tenant_id', $tenant->id);
        Context::add('tenant', $tenant->slug);
    }

    public function forget(): void
    {
        $this->tenant = null;
        $this->db->apply(null);
        Context::forget(['tenant_id', 'tenant']);
    }

    /**
     * Ejecuta algo como un cliente concreto y restaura el estado anterior.
     *
     * @template T
     * @param  callable(Tenant): T  $callback
     * @return T
     */
    public function run(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->set($tenant);

        try {
            $result = $callback($tenant);

            // Job::dispatch() solo encola al destruirse el PendingDispatch. Si se
            // devuelve, se encolaría DESPUÉS de salir del cliente, sin cliente.
            if ($result instanceof \Illuminate\Foundation\Bus\PendingDispatch) {
                throw new \LogicException('No devuelvas Job::dispatch() desde TenantContext::run(); llámalo dentro de un bloque { }.');
            }

            return $result;
        } finally {
            $previous ? $this->set($previous) : $this->forget();
        }
    }

    /** Re-aplica el cliente en una conexión recién establecida (reconexión). */
    public function reapplyOn(\Illuminate\Database\Connection $connection): void
    {
        if ($this->tenant) {
            $this->db->applyOn($connection, $this->tenant->id);
        }
    }
}
