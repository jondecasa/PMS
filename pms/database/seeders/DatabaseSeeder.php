<?php

namespace Database\Seeders;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Datos de demostración: una celda local y dos clientes con sus alojamientos.
 * Usuario de cada cliente: recepcion@{slug}.test / password
 */
class DatabaseSeeder extends Seeder
{
    private const TENANTS = [
        'olivar' => [
            'name' => 'Casa Rural El Olivar',
            'city' => 'Cabezuela del Valle', 'province' => 'Cáceres',
            'types' => [
                ['Habitación doble', 2, 85, ['Almendro', 'Castaño', 'Cerezo', 'Encina', 'Nogal', 'Roble']],
                ['Suite con chimenea', 3, 130, ['Suite Olivo', 'Suite Higuera']],
                ['Apartamento 4 pax', 4, 150, ['El Pajar', 'La Cuadra']],
            ],
        ],
        'hostal-mar' => [
            'name' => 'Hostal Brisa del Mar',
            'city' => 'Conil de la Frontera', 'province' => 'Cádiz',
            'types' => [
                ['Individual', 1, 55, ['101', '102']],
                ['Doble', 2, 75, ['201', '202', '203', '204']],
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

        foreach (self::TENANTS as $slug => $spec) {
            $entry = DirectoryTenant::where('slug', $slug)->first()
                ?? app(TenantProvisioner::class)->provision($spec['name'], $slug, $cell->id);

            // Si la base de la celda se recreó, el directorio ya lo tenía: se rehace en local.
            $tenant = Tenant::find($entry->id)
                ?? app(TenantRegistry::class)->createLocal($entry->id, $entry->slug, $entry->name);

            app(TenantContext::class)->run($tenant, fn () => $this->seedTenant($slug, $spec));
            $this->command?->info("Cliente {$spec['name']}: recepcion@{$slug}.test / password");
        }
    }

    private function seedTenant(string $slug, array $spec): void
    {
        if (Property::exists()) {
            return;
        }

        User::create(['name' => 'Recepción', 'email' => "recepcion@{$slug}.test", 'password' => 'password', 'role' => 'propietario']);

        $property = Property::create([
            'name' => $spec['name'], 'city' => $spec['city'], 'province' => $spec['province'],
        ]);

        $units = collect();
        $sort = 0;
        foreach ($spec['types'] as [$name, $capacity, $rate, $unitNames]) {
            $type = $property->unitTypes()->create(['name' => $name, 'capacity' => $capacity, 'base_rate' => $rate]);
            foreach ($unitNames as $u) {
                $units->push($property->units()->create(['unit_type_id' => $type->id, 'name' => $u, 'sort' => $sort++]));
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
