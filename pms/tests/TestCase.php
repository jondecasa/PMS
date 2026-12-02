<?php

namespace Tests;

use App\Models\User;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--database' => 'directory',
            '--path' => 'database/migrations-directory',
        ]);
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
            $user = User::create(['name' => 'Recepción', 'email' => "recepcion@{$slug}.test", 'password' => 'secret-pass']);
            $property = Property::create(['name' => "Alojamiento {$slug}"]);
            $type = $property->unitTypes()->create(['name' => 'Doble', 'capacity' => 2, 'base_rate' => 100]);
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

    protected function tokenFor(User $user, Tenant $tenant): string
    {
        return $this->ctx()->run($tenant, fn () => $user->createToken('test')->plainTextToken);
    }
}
