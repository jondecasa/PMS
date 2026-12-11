<?php

namespace Tests;

use App\Models\User;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase {
        refreshTestDatabase as refreshCellDatabase;
    }

    /** Cada test corre dentro de una transacción en la celda y en el directorio. */
    protected array $connectionsToTransact = [null, 'directory'];

    /** El directorio (su propia base) se migra una vez por proceso, como la celda. */
    protected function refreshTestDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh', [
                '--database' => 'directory',
                '--path' => 'database/migrations-directory',
            ]);
        }
        $this->refreshCellDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Las peticiones de prueba de Symfony dicen «en-us» por defecto: los tests van en español.
        $this->withHeader('Accept-Language', 'es-ES,es;q=0.9');
        // Los tests no dependen del frontend compilado (en CI no hay public/build).
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->forget();
        parent::tearDown();
    }

    protected function ctx(): TenantContext
    {
        return app(TenantContext::class);
    }

    protected function makeTenant(string $slug): Tenant
    {
        return app(TenantRegistry::class)->createLocal((string) Str::uuid(), $slug, ucfirst($slug));
    }

    /**
     * Cliente con un alojamiento, dos unidades, un usuario y una reserva.
     *
     * @return array{tenant: Tenant, user: User, property: Property, units: array<Unit>, reservation: Reservation}
     */
    protected function makeTenantWithData(string $slug): array
    {
        $tenant = $this->makeTenant($slug);

        return $this->ctx()->run($tenant, function () use ($tenant, $slug) {
            $user = User::create([
                'name' => 'Recepción', 'email' => "recepcion@{$slug}.test", 'password' => 'secret-pass',
                'role' => 'propietario', 'all_properties' => true,
            ]);
            $entity = LegalEntity::create(['name' => "Sociedad {$slug} SL", 'tax_id' => 'B'.str_pad((string) crc32($slug), 8, '0')]);
            $property = Property::create(['name' => "Alojamiento {$slug}", 'legal_entity_id' => $entity->id]);
            $type = \App\Modules\Properties\Models\UnitType::create(['name' => 'Doble', 'capacity' => 2, 'base_rate' => 100]);
            $units = [
                $property->units()->create(['unit_type_id' => $type->id, 'name' => 'A1', 'sort' => 0]),
                $property->units()->create(['unit_type_id' => $type->id, 'name' => 'A2', 'sort' => 1]),
            ];
            $reservation = app(CreateReservation::class)->handle([
                'unit_id' => $units[0]->id,
                'arrival' => '2027-03-01',
                'departure' => '2027-03-04',
                'holder_name' => "Titular {$slug}",
            ]);

            return compact('tenant', 'user', 'property', 'units', 'reservation');
        });
    }

    /**
     * Temporada pintada en el calendario de un alojamiento, con su precio por
     * tipología en una tarifa (la base, por defecto).
     *
     * @param  array<string, float|int>  $prices  unit_type_id => precio por noche
     */
    protected function paintSeason(Tenant $tenant, string $propertyId, string $name, string $from, string $to, array $prices, string $tariff = 'base'): \App\Modules\Rates\Models\PriceSeason
    {
        return $this->ctx()->run($tenant, function () use ($propertyId, $name, $from, $to, $prices, $tariff) {
            $season = \App\Modules\Rates\Models\PriceSeason::firstOrCreate(['property_id' => $propertyId, 'name' => $name], ['color' => '#3b82f6']);
            for ($d = \Carbon\CarbonImmutable::parse($from); $d->lte(\Carbon\CarbonImmutable::parse($to)); $d = $d->addDay()) {
                \App\Modules\Rates\Models\PriceSeasonDay::updateOrCreate(['property_id' => $propertyId, 'date' => $d->toDateString()], ['price_season_id' => $season->id]);
            }
            foreach ($prices as $typeId => $price) {
                \App\Modules\Rates\Models\TariffPrice::updateOrCreate(
                    ['property_id' => $propertyId, 'tariff' => $tariff, 'price_season_id' => $season->id, 'unit_type_id' => $typeId],
                    ['price' => $price],
                );
            }

            return $season;
        });
    }

    /** Empresa del PMS que emite las facturas de suscripción (cliente "plataforma"). */
    protected function makePlatform(): Tenant
    {
        $tenant = $this->makeTenant(config('billing.issuer.tenant'));
        $this->ctx()->run($tenant, function () {
            $e = LegalEntity::create(['name' => 'Kaku Software SL', 'tax_id' => 'B99999999', 'city' => 'Madrid']);
            Property::create(['name' => 'Servicios de Kaku', 'legal_entity_id' => $e->id]);
        });

        return $tenant;
    }

    protected function tokenFor(User $user, Tenant $tenant): string
    {
        return $this->ctx()->run($tenant, fn () => $user->createToken('test')->plainTextToken);
    }
}
