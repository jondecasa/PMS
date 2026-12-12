<?php

namespace App\Console\Commands;

use App\Tenancy\Transfer\TenantTransfer;
use Illuminate\Console\Command;

/** Paso 2 del traslado, en la celda de destino: importa el fichero. El cliente queda bloqueado hasta el paso 3. */
class TenantImport extends Command
{
    protected $signature = 'tenant:import
        {file : Fichero de traslado}
        {--key= : Clave de traslado que dio tenant:export}';

    protected $description = 'Traslado entre celdas (2/4): importa un cliente exportado de otra celda';

    public function handle(TenantTransfer $transfer): int
    {
        $key = $this->option('key') ?: $this->secret('Clave de traslado');
        try {
            $manifest = $transfer->inspect($this->argument('file'), (string) $key);
            $this->line("Cliente {$manifest['tenant']['name']} ({$manifest['tenant']['slug']}), desde {$manifest['source_cell']}, exportado el {$manifest['exported_at']}.");
            $tenant = $transfer->import($this->argument('file'), (string) $key);
        } catch (\Throwable $e) {
            $this->error("No se ha importado nada: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("{$tenant->slug} importado en ".config('cells.id').'. Sigue bloqueado hasta cambiar la ruta en el directorio:');
        $this->line("  php artisan tenant:move {$tenant->slug} ".config('cells.id'));

        return self::SUCCESS;
    }
}
