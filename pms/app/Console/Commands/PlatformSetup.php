<?php

namespace App\Console\Commands;

use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Da de alta la empresa del PMS como emisora de las facturas de suscripción:
 * un cliente "plataforma" con su sociedad fiscal y un usuario administrador
 * (entra en {slug}.dominio para ver, rectificar y anular esas facturas).
 */
class PlatformSetup extends Command
{
    protected $signature = 'platform:setup
        {name : Razón social de la empresa de Kaku}
        {tax_id : NIF/CIF}
        {--address= : Dirección fiscal}
        {--city= : Localidad}
        {--postal-code=}
        {--email= : Usuario administrador (por defecto admin@{slug}.test)}';

    protected $description = 'Configura la empresa que factura la suscripción de Kaku (Verifactu)';

    public function handle(TenantProvisioner $provisioner, TenantContext $context): int
    {
        $slug = config('billing.issuer.tenant');
        $entry = DirectoryTenant::where('slug', $slug)->first() ?? $provisioner->provision($this->argument('name'), $slug);
        $tenant = Tenant::findOrFail($entry->id);

        $password = null;
        $context->run($tenant, function () use (&$password, $slug) {
            $entity = LegalEntity::updateOrCreate(['tax_id' => strtoupper($this->argument('tax_id'))], array_filter([
                'name' => $this->argument('name'),
                'address' => $this->option('address'),
                'city' => $this->option('city'),
                'postal_code' => $this->option('postal-code'),
            ]));
            Property::firstOrCreate(['legal_entity_id' => $entity->id], ['name' => 'Servicios de '.config('app.name'), 'type' => 'hotel']);

            $email = $this->option('email') ?: "admin@{$slug}.test";
            if (! User::where('email', $email)->exists()) {
                $password = Str::password(16, symbols: false);
                User::create(['name' => 'Administración', 'email' => $email, 'password' => $password, 'role' => 'propietario', 'all_properties' => true]);
            }
        });

        $this->info("Emisora configurada: {$this->argument('name')} ({$this->argument('tax_id')}) en el cliente '{$slug}'.");
        if ($password) {
            $this->warn("Usuario creado. Guarda ahora la contraseña, no se volverá a mostrar: {$password}");
        }

        return self::SUCCESS;
    }
}
