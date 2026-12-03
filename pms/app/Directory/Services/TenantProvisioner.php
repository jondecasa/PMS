<?php

namespace App\Directory\Services;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Alta de un cliente: lo registra en el directorio, elige celda y crea su
 * espacio en esa celda (registro local y clave de cifrado propia).
 */
class TenantProvisioner
{
    public function __construct(
        private CellPlacement $placement,
        private CellClient $cells,
        private CellRouter $router,
    ) {}

    public function provision(string $name, ?string $slug = null, ?string $cellId = null, ?string $region = null): DirectoryTenant
    {
        $slug = Str::slug($slug ?: $name);
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])?$/', $slug)) {
            throw new InvalidArgumentException("Identificador no válido para subdominio: {$slug}");
        }
        if (DirectoryTenant::where('slug', $slug)->exists()) {
            throw new InvalidArgumentException("Ya existe un cliente con el identificador {$slug}");
        }

        $tenant = DB::connection(config('cells.directory_connection'))->transaction(function () use ($name, $slug, $cellId, $region) {
            $cell = $cellId ? Cell::findOrFail($cellId) : $this->placement->choose($region);

            return DirectoryTenant::create([
                'slug' => $slug,
                'name' => $name,
                'cell_id' => $cell->id,
                'status' => 'active',
                // Tarifa vigente al contratar: se le respeta aunque luego cambien los precios.
                'price_list' => \App\Modules\Billing\PriceList::currentVersion(),
            ]);
        });

        // Fuera de la transacción del directorio: si la celda falla, el
        // cliente queda en el directorio marcado para reintentar.
        try {
            $this->cells->provisionTenant($tenant->cell, $tenant);
        } catch (\Throwable $e) {
            $tenant->forceFill(['status' => 'provisioning_failed'])->save();
            throw $e;
        }

        $this->router->forget($slug);

        return $tenant;
    }
}
