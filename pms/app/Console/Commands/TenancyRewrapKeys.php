<?php

namespace App\Console\Commands;

use App\Tenancy\Encryption\TenantKeyring;
use App\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Vuelve a envolver la clave de datos de cada cliente de esta celda con la
 * clave maestra actual: tras rotar TENANT_MASTER_KEY, al pasar de la clave
 * local a un KMS o al rotar la clave en el KMS. Los datos cifrados no se
 * tocan (la clave de datos es la misma). Se puede repetir sin riesgo.
 */
class TenancyRewrapKeys extends Command
{
    protected $signature = 'tenancy:rewrap-keys
        {--check : Solo comprobar que todas las claves se pueden abrir}
        {--tenant= : Solo este cliente (slug)}';

    protected $description = 'Vuelve a envolver las claves de cliente con la clave maestra o el KMS actual';

    public function handle(TenantKeyring $keyring): int
    {
        $tenants = Tenant::whereNotNull('wrapped_key')->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->orderBy('slug')->get();
        $failed = 0;
        foreach ($tenants as $tenant) {
            try {
                $this->option('check') ? $keyring->dataKey($tenant->id) : $keyring->rewrap($tenant);
                $this->line(($this->option('check') ? 'OK ' : 'Reenvuelta ')."{$tenant->slug}");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("{$tenant->slug}: {$e->getMessage()}");
            }
        }
        $keyring->flush();
        $this->info(sprintf('%d clientes, %d con error (envoltorio: %s).', $tenants->count(), $failed, config('tenancy.key_wrapper')));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
