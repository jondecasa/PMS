<?php

namespace App\Console\Commands;

use App\Directory\Services\CellRouter;
use App\Tenancy\Models\Tenant;
use App\Tenancy\Transfer\TenantTransfer;
use Illuminate\Console\Command;

/** Paso 4 del traslado, en la celda de origen: borra la copia vieja del cliente y destruye su clave. */
class TenantPurge extends Command
{
    protected $signature = 'tenant:purge
        {slug : Cliente ya trasladado}
        {--force : Sin confirmación}';

    protected $description = 'Traslado entre celdas (4/4): borra de esta celda un cliente ya trasladado';

    public function handle(TenantTransfer $transfer, CellRouter $router): int
    {
        $tenant = Tenant::where('slug', $this->argument('slug'))->firstOrFail();
        if ($tenant->status !== TenantTransfer::MOVING) {
            $this->error('Solo se borra un cliente bloqueado para el traslado. Este está «'.$tenant->status.'».');

            return self::FAILURE;
        }
        // Si el directorio sabe dónde está y sigue apuntando aquí, el traslado no ha terminado.
        try {
            $route = $router->resolve($tenant->slug);
        } catch (\Throwable) {
            $route = null; // celda sin acceso al directorio: se confía en la confirmación
        }
        if ($route && $route['cell_id'] === config('cells.id')) {
            $this->error('El directorio aún dirige este cliente a esta celda. Ejecuta antes tenant:move.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm("Se borrarán de esta celda todos los datos de {$tenant->slug} y su clave. ¿Seguir?")) {
            return self::FAILURE;
        }

        $n = $transfer->purge($tenant);
        $this->info("{$tenant->slug} borrado de ".config('cells.id').": {$n} filas, sus ficheros y su clave.");

        return self::SUCCESS;
    }
}
