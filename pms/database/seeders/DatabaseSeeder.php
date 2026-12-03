<?php

namespace Database\Seeders;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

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
                ['Propietario', 'recepcion@olivar.test', 'propietario', null],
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
                ['Propietario', 'recepcion@hostal-mar.test', 'propietario', null],
            ],
        ],
    ];

    private const GUESTS = ['Marta Gil', 'Andrés Vidal', 'Lucía Martín', 'Pierre Lefèvre', 'Emma Schneider', 'Carmen Ruiz', 'John Miller', 'Sofía Puig', 'Giulia Romano', 'Diego Fernández'];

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
        \Illuminate\Support\Facades\Artisan::call('platform:setup', ['name' => 'PENDIENTE - Empresa del PMS SL', 'tax_id' => 'B00000000', '--city' => 'Madrid']);
        $platform = Tenant::where('slug', config('billing.issuer.tenant'))->first();
        app(TenantContext::class)->run($platform, fn () => User::where('email', 'admin@'.config('billing.issuer.tenant').'.test')->update(['password' => bcrypt('password')]));
        $this->command?->info('Empresa del PMS: admin@'.config('billing.issuer.tenant').'.test / password');

        foreach (self::TENANTS as $slug => $spec) {
            $entry = DirectoryTenant::where('slug', $slug)->first()
                ?? app(TenantProvisioner::class)->provision($spec['name'], $slug, $cell->id);

            // Si la base de la celda se recreó, el directorio ya lo tenía: se rehace en local.
            $tenant = Tenant::find($entry->id)
                ?? app(TenantRegistry::class)->createLocal($entry->id, $entry->slug, $entry->name);

            app(TenantContext::class)->run($tenant, fn () => $this->seedTenant($spec));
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

        $units = collect();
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
                        $units->push($property->units()->create(['unit_type_id' => $t->id, 'name' => $u, 'sort' => $sort++]));
                    }
                }
            }
        }

        foreach ($spec['users'] as [$name, $email, $role, $only]) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => 'password', 'role' => $role, 'all_properties' => $only === null]);
            if ($only) {
                $user->syncProperties(Property::whereIn('name', $only)->pluck('id')->all());
            }
        }

        // Reservas repartidas en las próximas tres semanas, sin solapes.
        $create = app(CreateReservation::class);
        $channels = ['direct', 'booking', 'airbnb', 'expedia'];
        $i = 0;
        foreach ($units as $unit) {
            $day = -2 + ($i % 3);
            while ($day < 21) {
                $nights = 1 + (($i * 7) % 4);
                $create->handle([
                    'unit_id' => $unit->id,
                    'arrival' => today()->addDays($day)->toDateString(),
                    'departure' => today()->addDays($day + $nights)->toDateString(),
                    'holder_name' => self::GUESTS[$i % count(self::GUESTS)],
                    'adults' => min(2, $unit->unitType->capacity),
                    'channel' => $channels[$i % 4],
                ]);
                $day += $nights + 1 + ($i % 3);
                $i++;
            }
        }

        // Estado coherente con las fechas: lo pasado ya salió, lo que empezó está en casa.
        $today = today()->toDateString();
        Reservation::where('departure', '<', $today)->update(['status' => Reservation::CHECKED_OUT, 'paid' => DB::raw('total'), 'ses_status' => 'sent']);
        Reservation::where('arrival', '<', $today)->where('departure', '>=', $today)
            ->update(['status' => Reservation::CHECKED_IN, 'ses_status' => 'sent', 'ses_reference' => 'SES-DEMO', 'checked_in_at' => now()->subDay()]);
        // Las de OTA que cobra el canal (Airbnb, Expedia) llegan pagadas.
        Reservation::whereIn('channel', ['airbnb', 'expedia'])->update(['paid' => DB::raw('total')]);
    }
}
