<?php

namespace Database\Seeders;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Demo\DemoScenario;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRegistry;
use Illuminate\Database\Seeder;

/**
 * Datos de demostración: una celda local y dos clientes.
 *
 * - olivar: un dueño con DOS sociedades y DOS alojamientos (casa rural y
 *   apartamentos) gestionados juntos, y una recepcionista que solo ve los
 *   apartamentos.
 * - hostal-mar: un alojamiento.
 *
 * Contraseña de todos los usuarios de demo: password
 */
class DatabaseSeeder extends Seeder
{
    private const TENANTS = [
        'olivar' => [
            'name' => 'Grupo El Olivar',
            'entities' => [
                ['Olivar Turismo Rural SL', 'B10234567', 'Cabezuela del Valle', [
                    ['Casa Rural El Olivar', 'rural', 'Cabezuela del Valle', 'Cáceres', [
                        ['Habitación doble', 2, 85, ['Almendro', 'Castaño', 'Cerezo', 'Encina', 'Nogal', 'Roble']],
                        ['Suite con chimenea', 3, 130, ['Suite Olivo', 'Suite Higuera']],
                    ]],
                ]],
                ['Pajar Apartamentos SL', 'B10765432', 'Jerte', [
                    ['Apartamentos El Pajar', 'apartamentos', 'Jerte', 'Cáceres', [
                        ['Apartamento 1 dormitorio', 2, 95, ['Pajar 1', 'Pajar 2', 'Pajar 3']],
                        ['Apartamento 4 pax', 4, 150, ['El Granero', 'La Cuadra']],
                    ]],
                ]],
            ],
            'users' => [
                ['Recepción', 'recepcion@olivar.test', 'recepcion', null],
                ['Propietario', 'propietario@olivar.test', 'propietario', null],
                ['Recepción apartamentos', 'apartamentos@olivar.test', 'recepcion', ['Apartamentos El Pajar']],
                ['Limpieza casa rural', 'limpieza@olivar.test', 'limpieza', ['Casa Rural El Olivar']],
                ['Gestoría', 'contabilidad@olivar.test', 'contabilidad', null],
            ],
        ],
        'hostal-mar' => [
            'name' => 'Hostal Brisa del Mar',
            'entities' => [
                ['Brisa del Mar Hostelería SL', 'B11223344', 'Conil de la Frontera', [
                    ['Hostal Brisa del Mar', 'hostal', 'Conil de la Frontera', 'Cádiz', [
                        ['Individual', 1, 55, ['101', '102']],
                        ['Doble', 2, 75, ['201', '202', '203', '204']],
                    ]],
                ]],
            ],
            'users' => [
                ['Recepción', 'recepcion@hostal-mar.test', 'recepcion', null],
                ['Propietario', 'propietario@hostal-mar.test', 'propietario', null],
            ],
        ],
    ];

    public function run(): void
    {
        $cell = Cell::updateOrCreate(['id' => config('cells.id')], [
            'name' => 'Celda local',
            'region' => 'local',
            'base_url' => config('app.url'),
            'status' => Cell::OPEN,
            'capacity' => config('cells.default_capacity'),
        ]);

        // Empresa del PMS que emite las facturas de suscripción (datos PROVISIONALES:
        // en un entorno real, php artisan platform:setup "Razón social" NIF).
        \Illuminate\Support\Facades\Artisan::call('platform:setup', ['name' => 'PENDIENTE - Kaku SL', 'tax_id' => 'B00000000', '--city' => 'Madrid']);
        $platform = Tenant::where('slug', config('billing.issuer.tenant'))->first();
        app(TenantContext::class)->run($platform, fn () => User::where('email', 'admin@'.config('billing.issuer.tenant').'.test')->update(['password' => bcrypt('password')]));
        $this->command?->info('Empresa de Kaku: admin@'.config('billing.issuer.tenant').'.test / password');

        foreach (self::TENANTS as $slug => $spec) {
            $entry = DirectoryTenant::where('slug', $slug)->first()
                ?? app(TenantProvisioner::class)->provision($spec['name'], $slug, $cell->id);

            // Si la base de la celda se recreó, el directorio ya lo tenía: se rehace en local.
            $tenant = Tenant::find($entry->id)
                ?? app(TenantRegistry::class)->createLocal($entry->id, $entry->slug, $entry->name);

            app(TenantContext::class)->run($tenant, function () use ($spec) {
                $this->seedTenant($spec);
                $this->seedUsers($spec['users']);
            });
            foreach ($spec['users'] as [, $email]) {
                $this->command?->info("{$spec['name']}: {$email} / password");
            }
        }
    }

    private function seedTenant(array $spec): void
    {
        if (Property::exists()) {
            return;
        }

        foreach ($spec['entities'] as [$entityName, $taxId, $entityCity, $properties]) {
            $entity = LegalEntity::create(['name' => $entityName, 'tax_id' => $taxId, 'city' => $entityCity]);
            foreach ($properties as [$name, $type, $city, $province, $types]) {
                $property = Property::create([
                    'name' => $name, 'type' => $type, 'legal_entity_id' => $entity->id, 'city' => $city, 'province' => $province,
                ]);
                $sort = 0;
                foreach ($types as [$typeName, $capacity, $rate, $unitNames]) {
                    $t = \App\Modules\Properties\Models\UnitType::create(['name' => $typeName, 'capacity' => $capacity, 'base_rate' => $rate]);
                    foreach ($unitNames as $u) {
                        $property->units()->create(['unit_type_id' => $t->id, 'name' => $u, 'sort' => $sort++]);
                    }
                }
            }
        }

        $this->seedUsers($spec['users']);

        // Reservas alrededor de hoy (el mismo escenario que regenera el botón de demo).
        app(DemoScenario::class)->populate();
    }

    /**
     * El equipo de la cuenta demo (idempotente: también corrige cuentas ya creadas).
     * Antes el propietario entraba con recepcion@…: pasa a propietario@… y
     * recepcion@… es una recepcionista.
     */
    private function seedUsers(array $users): void
    {
        $owner = collect($users)->first(fn ($u) => $u[2] === 'propietario');
        $front = collect($users)->first(fn ($u) => $u[2] === 'recepcion' && str_starts_with($u[1], 'recepcion@'));
        if ($owner && $front && ! User::where('email', $owner[1])->exists()) {
            User::where('email', $front[1])->where('role', 'propietario')->update(['email' => $owner[1]]);
        }

        foreach ($users as [$name, $email, $role, $only]) {
            if (User::where('email', $email)->exists()) {
                continue;
            }
            $user = User::create(['name' => $name, 'email' => $email, 'password' => 'password', 'role' => $role, 'all_properties' => $only === null]);
            if ($only) {
                $user->syncProperties(Property::whereIn('name', $only)->pluck('id')->all());
            }
        }
    }
}
