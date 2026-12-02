<?php

namespace App\Console\Commands;

use App\Directory\Services\TenantProvisioner;
use Illuminate\Console\Command;

class TenantCreate extends Command
{
    protected $signature = 'tenant:create
        {name : Nombre comercial del cliente}
        {--slug= : Subdominio (por defecto, a partir del nombre)}
        {--cell= : Forzar una celda concreta (p. ej. una dedicada)}
        {--region= : Región preferida}';

    protected $description = 'Da de alta un cliente: directorio + espacio en su celda + clave de cifrado';

    public function handle(TenantProvisioner $provisioner): int
    {
        $tenant = $provisioner->provision(
            $this->argument('name'),
            $this->option('slug'),
            $this->option('cell'),
            $this->option('region'),
        );

        $this->info("Cliente {$tenant->name} ({$tenant->slug}) creado en {$tenant->cell_id}. Id: {$tenant->id}");

        return self::SUCCESS;
    }
}
