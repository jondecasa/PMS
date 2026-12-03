<?php

namespace App\Directory\Services;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Tenancy\TenantRegistry;
use Illuminate\Support\Facades\Http;

/**
 * Cómo habla el directorio con una celda. Si la celda es esta misma
 * instalación se llama en proceso; si es otra, por su API interna firmada.
 */
class CellClient
{
    public function __construct(private TenantRegistry $registry) {}

    public function provisionTenant(Cell $cell, DirectoryTenant $tenant): void
    {
        if ($cell->id === config('cells.id')) {
            $this->registry->createLocal($tenant->id, $tenant->slug, $tenant->name);

            return;
        }

        Http::withToken((string) config('services.cells.internal_token'))
            ->acceptJson()
            ->timeout(15)
            ->post(rtrim($cell->base_url, '/').'/internal/tenants', [
                'id' => $tenant->id,
                'slug' => $tenant->slug,
                'name' => $tenant->name,
            ])
            ->throw();
    }

    /** Activa o suspende el espacio del cliente en su celda (una cuenta suspendida no abre). */
    public function setTenantStatus(Cell $cell, DirectoryTenant $tenant, string $status): void
    {
        if ($cell->id === config('cells.id')) {
            \App\Tenancy\Models\Tenant::whereKey($tenant->id)->update(['status' => $status]);

            return;
        }

        Http::withToken((string) config('services.cells.internal_token'))
            ->acceptJson()
            ->timeout(15)
            ->put(rtrim($cell->base_url, '/')."/internal/tenants/{$tenant->id}/status", ['status' => $status])
            ->throw();
    }
}
