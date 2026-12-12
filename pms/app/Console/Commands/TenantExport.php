<?php

namespace App\Console\Commands;

use App\Tenancy\Models\Tenant;
use App\Tenancy\Transfer\Bundle;
use App\Tenancy\Transfer\TenantTransfer;
use Illuminate\Console\Command;

/**
 * Paso 1 del traslado, en la celda de origen: bloquea al cliente (nadie entra
 * mientras se traslada) y lo exporta a un fichero cifrado.
 */
class TenantExport extends Command
{
    protected $signature = 'tenant:export
        {slug : Cliente}
        {--file= : Fichero de salida (por defecto, en storage/app/transfers)}
        {--cancel : Anular un traslado empezado: desbloquea al cliente en esta celda}';

    protected $description = 'Traslado entre celdas (1/4): bloquea al cliente y lo exporta cifrado';

    public function handle(TenantTransfer $transfer): int
    {
        $tenant = Tenant::where('slug', $this->argument('slug'))->firstOrFail();

        if ($this->option('cancel')) {
            if ($tenant->status !== TenantTransfer::MOVING) {
                $this->error('El cliente no está en traslado.');

                return self::FAILURE;
            }
            $tenant->forceFill(['status' => Tenant::ACTIVE])->save();
            $this->info("Traslado anulado: {$tenant->slug} vuelve a estar activo en esta celda. Si ya se importó en otra, bórralo allí con tenant:purge.");

            return self::SUCCESS;
        }
        if (! in_array($tenant->status, [Tenant::ACTIVE, TenantTransfer::MOVING], true)) {
            $this->error("El cliente está «{$tenant->status}»: solo se trasladan clientes activos.");

            return self::FAILURE;
        }

        $file = $this->option('file') ?: storage_path('app/transfers/'.$tenant->slug.'-'.now()->format('Ymd-His').'.kaku');
        @mkdir(dirname($file), 0700, true);
        $key = Bundle::newKey();

        $tenant->forceFill(['status' => TenantTransfer::MOVING])->save();
        try {
            $counts = $transfer->export($tenant, $file, $key);
        } catch (\Throwable $e) {
            @unlink($file);
            $this->error("No se ha podido exportar: {$e->getMessage()}");
            $this->warn('El cliente sigue bloqueado. Corrige el problema y repite, o anula con --cancel.');

            return self::FAILURE;
        }
        @chmod($file, 0600);

        $this->info(sprintf('%s exportado: %d filas en %d tablas, %s.', $tenant->slug, array_sum($counts), count(array_filter($counts)), $this->size(filesize($file))));
        $this->line("Fichero: {$file}");
        $this->line("Clave de traslado (pásala por otro canal, no junto al fichero): {$key}");
        $this->newLine();
        $this->line('Siguientes pasos:');
        $this->line("  2. En la celda de destino: php artisan tenant:import <fichero> --key=<clave>");
        $this->line("  3. En el directorio:       php artisan tenant:move {$tenant->slug} <celda de destino>");
        $this->line("  4. Aquí, tras comprobarlo: php artisan tenant:purge {$tenant->slug}");

        return self::SUCCESS;
    }

    private function size(int $bytes): string
    {
        return $bytes > 1048576 ? round($bytes / 1048576, 1).' MB' : round($bytes / 1024, 1).' KB';
    }
}
