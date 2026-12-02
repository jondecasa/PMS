<?php

namespace App\Directory\Services;

use App\Directory\Models\DirectoryTenant;
use Illuminate\Support\Facades\Cache;

/**
 * Resuelve en qué celda vive un cliente. Lo usan la pantalla de login
 * central, el enrutador de webhooks (Channex, Stripe) y las celdas cuando
 * reciben una petición de un cliente que no es suyo.
 */
class CellRouter
{
    /** @return array{tenant_id: string, slug: string, cell_id: string, base_url: string, status: string}|null */
    public function resolve(string $slug): ?array
    {
        $ttl = (int) config('cells.route_cache_ttl');

        return Cache::remember("directory:route:{$slug}", $ttl, function () use ($slug) {
            $tenant = DirectoryTenant::with('cell')->where('slug', $slug)->first();

            return $tenant ? [
                'tenant_id' => $tenant->id,
                'slug' => $tenant->slug,
                'cell_id' => $tenant->cell_id,
                'base_url' => $tenant->cell->base_url,
                'status' => $tenant->status,
            ] : null;
        });
    }

    public function forget(string $slug): void
    {
        Cache::forget("directory:route:{$slug}");
    }
}
