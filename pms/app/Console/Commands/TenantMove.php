<?php

namespace App\Console\Commands;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\CellClient;
use App\Directory\Services\CellRouter;
use App\Tenancy\Transfer\TenantTransfer;
use Illuminate\Console\Command;

/**
 * Paso 3 del traslado, en el directorio: comprueba que la celda de destino
 * tiene al cliente importado, lo activa allí y cambia la ruta. Desde ese
 * momento el login, el subdominio y los webhooks van a la celda nueva.
 */
class TenantMove extends Command
{
    protected $signature = 'tenant:move
        {slug : Cliente}
        {cell : Celda de destino}';

    protected $description = 'Traslado entre celdas (3/4): activa al cliente en la celda de destino y cambia la ruta en el directorio';

    public function handle(CellClient $cells, CellRouter $router): int
    {
        $tenant = DirectoryTenant::where('slug', $this->argument('slug'))->firstOrFail();
        $target = Cell::find($this->argument('cell'));
        if (! $target) {
            $this->error('No existe la celda '.$this->argument('cell').'.');

            return self::FAILURE;
        }
        if ($tenant->cell_id === $target->id) {
            $this->error("{$tenant->slug} ya está en {$target->id}.");

            return self::FAILURE;
        }
        if ($target->status === Cell::CLOSED) {
            $this->error("La celda {$target->id} está cerrada.");

            return self::FAILURE;
        }

        $info = $cells->tenantInfo($target, $tenant);
        if (! $info) {
            $this->error("{$target->id} no tiene a {$tenant->slug}: importa antes el fichero allí (tenant:import).");

            return self::FAILURE;
        }
        if ($info['status'] !== TenantTransfer::MOVING) {
            $this->error("En {$target->id}, {$tenant->slug} está «{$info['status']}» y no «moving»: no parece un traslado en curso.");

            return self::FAILURE;
        }

        $from = $tenant->cell_id;
        // Activo según el directorio (si estaba suspendido, sigue suspendido en la celda nueva).
        $cells->setTenantStatus($target, $tenant, $tenant->status === 'active' ? 'active' : 'suspended');
        $tenant->forceFill(['cell_id' => $target->id])->save();
        $router->forget($tenant->slug);

        $this->info("{$tenant->slug} ya funciona en {$target->id} (antes en {$from}).");
        $this->line("Cuando lo hayas comprobado, borra la copia vieja en {$from}: php artisan tenant:purge {$tenant->slug}");

        return self::SUCCESS;
    }
}
