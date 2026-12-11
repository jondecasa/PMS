<?php

namespace App\Modules\Demo;

use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitType;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRegistry;
use InvalidArgumentException;

/**
 * Los espacios de demostración (un cliente cada uno) y su estructura:
 * sociedades, alojamientos, tipologías, unidades y equipo.
 *
 * - olivar: «Demo apartamentos». Un dueño con DOS sociedades y DOS alojamientos
 *   (casa rural y apartamentos) gestionados juntos.
 * - hotel: «Demo hotel». Un hotel de 6 plantas con 12 habitaciones cada una,
 *   numeradas planta + habitación: la 605 es la quinta de la sexta planta.
 * - hostal-mar: un hostal pequeño.
 *
 * Contraseña de todos los usuarios de demo: password
 */
class DemoSpaces
{
    public static function spaces(): array
    {
        return [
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
            'hotel' => [
                'name' => 'Hotel Mirador',
                'entities' => [
                    ['Mirador Hoteles SL', 'B45123456', 'Toledo', [
                        ['Hotel Mirador', 'hotel', 'Toledo', 'Toledo', self::hotelTypes()],
                    ]],
                ],
                'users' => [
                    ['Recepción', 'recepcion@hotel.test', 'recepcion', null],
                    ['Dirección', 'gerente@hotel.test', 'gerente', null],
                    ['Gobernanta', 'pisos@hotel.test', 'limpieza', null],
                    ['Gestoría', 'contabilidad@hotel.test', 'contabilidad', null],
                    ['Propietario', 'propietario@hotel.test', 'propietario', null],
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
    }

    /**
     * 6 plantas × 12 habitaciones (101…112, …, 601…612). En cada planta: 01–02
     * individuales, 03–09 dobles, 10–11 dobles superiores y 12 junior suite.
     */
    public static function hotelTypes(): array
    {
        $kinds = [['Individual', 1, 70, [1, 2]], ['Doble', 2, 95, range(3, 9)], ['Doble superior', 2, 125, [10, 11]], ['Junior suite', 3, 170, [12]]];
        $types = [];
        foreach ($kinds as [$name, $capacity, $rate, $rooms]) {
            $units = [];
            foreach (range(1, 6) as $floor) {
                foreach ($rooms as $room) {
                    $units[] = sprintf('%d%02d', $floor, $room);
                }
            }
            $types[] = [$name, $capacity, $rate, $units];
        }

        return $types;
    }

    public function __construct(private TenantContext $context) {}

    /**
     * El cliente de un espacio demo; si no existe, lo crea con su estructura,
     * su equipo y las reservas alrededor de hoy.
     */
    public function ensure(string $slug, ?string $cellId = null): Tenant
    {
        $spec = self::spaces()[$slug] ?? throw new InvalidArgumentException("No hay un espacio demo {$slug}.");
        $entry = DirectoryTenant::where('slug', $slug)->first()
            ?? app(TenantProvisioner::class)->provision($spec['name'], $slug, $cellId ?? config('cells.id'));

        // Si la base de la celda se recreó, el directorio ya lo tenía: se rehace en local.
        $tenant = Tenant::find($entry->id)
            ?? app(TenantRegistry::class)->createLocal($entry->id, $entry->slug, $entry->name);

        $this->context->run($tenant, function () use ($spec) {
            $fresh = ! Property::exists();
            if ($fresh) {
                $this->seedStructure($spec['entities']);
            }
            $this->seedUsers($spec['users']);
            if ($fresh) {
                // Reservas alrededor de hoy (el mismo escenario que regenera el botón de demo).
                app(DemoScenario::class)->populate();
            }
        });

        return $tenant;
    }

    private function seedStructure(array $entities): void
    {
        foreach ($entities as [$entityName, $taxId, $entityCity, $properties]) {
            $entity = LegalEntity::create(['name' => $entityName, 'tax_id' => $taxId, 'city' => $entityCity]);
            foreach ($properties as [$name, $type, $city, $province, $types]) {
                $property = Property::create([
                    'name' => $name, 'type' => $type, 'legal_entity_id' => $entity->id, 'city' => $city, 'province' => $province,
                ]);
                $sort = 0;
                foreach ($types as [$typeName, $capacity, $rate, $unitNames]) {
                    $t = UnitType::create(['name' => $typeName, 'capacity' => $capacity, 'base_rate' => $rate]);
                    foreach ($unitNames as $u) {
                        $property->units()->create(['unit_type_id' => $t->id, 'name' => $u, 'sort' => $sort++]);
                    }
                }
            }
        }
    }

    /**
     * El equipo (idempotente: también corrige cuentas ya creadas). Antes el
     * propietario entraba con recepcion@…: pasa a propietario@… y recepcion@…
     * es una recepcionista.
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
