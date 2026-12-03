<?php

namespace Tests\Feature;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use Tests\TestCase;

/** Tipologías comunes a la cuenta, edición de unidades y mantenimiento. */
class UnitsSettingsTest extends TestCase
{
    private array $a;
    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        $this->h = ['X-Tenant' => 'a', 'Authorization' => 'Bearer '.$this->tokenFor($this->a['user'], $this->a['tenant'])];
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    public function test_una_tipologia_se_reutiliza_en_varios_alojamientos(): void
    {
        $this->actingAs($this->a['user']);
        $other = $this->as(fn () => Property::create(['name' => 'Otro', 'legal_entity_id' => $this->a['property']->legal_entity_id]));
        $type = $this->as(fn () => UnitType::first());

        $this->post($this->url("/configuracion/alojamientos/{$other->id}/unidades"), ['unit_type_id' => $type->id, 'names' => 'B1, B2'])
            ->assertSessionHasNoErrors();
        $this->post($this->url('/configuracion/tipologias'), ['name' => ' doble ', 'capacity' => 2, 'base_rate' => 90])
            ->assertSessionHasErrors('name'); // nombre repetido (sin distinguir mayúsculas)
        $this->post($this->url("/configuracion/alojamientos/{$other->id}/unidades"), ['unit_type_id' => $type->id, 'names' => 'B1'])
            ->assertSessionHasErrors('names'); // ya existe en ese alojamiento

        $this->as(function () use ($type, $other) {
            $this->assertSame(1, UnitType::count());
            $this->assertSame(2, Unit::where('property_id', $other->id)->where('unit_type_id', $type->id)->count());
        });
    }

    public function test_el_precio_propio_de_la_unidad_manda_sobre_el_de_la_tipologia(): void
    {
        $this->actingAs($this->a['user']);
        $u = $this->a['units'][1];
        $this->put($this->url("/configuracion/unidades/{$u->id}"), ['name' => 'A2 vistas', 'unit_type_id' => $u->unit_type_id, 'base_rate' => 150])
            ->assertSessionHasNoErrors();

        // Jueves a domingo: 150 + 180 + 180.
        $this->postJson('/api/reservations', ['unit_id' => $u->id, 'arrival' => '2027-03-04', 'departure' => '2027-03-07', 'holder_name' => 'X'], $this->h)
            ->assertCreated()->assertJsonPath('total', '510.00');
        $this->assertSame('A2 vistas', $this->as(fn () => $u->fresh()->name));
    }

    public function test_una_unidad_en_mantenimiento_no_admite_reservas_nuevas(): void
    {
        $this->actingAs($this->a['user']);
        [$a1, $a2] = $this->a['units'];

        $this->patch($this->url("/configuracion/unidades/{$a2->id}/mantenimiento"), ['maintenance' => true, 'reason' => 'Fuga de agua'])
            ->assertSessionHas('success');

        $this->postJson('/api/reservations', ['unit_id' => $a2->id, 'arrival' => '2027-05-01', 'departure' => '2027-05-03', 'holder_name' => 'X'], $this->h)
            ->assertStatus(409)->assertJsonFragment(['message' => 'A2 está en mantenimiento y no admite reservas. Fuga de agua']);

        // Tampoco se puede mover una reserva a ella...
        $r = $this->a['reservation'];
        $this->patchJson("/api/reservations/{$r->id}/move", ['unit_id' => $a2->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-04'], $this->h)
            ->assertStatus(409);

        // ...pero una reserva que ya está en una unidad en mantenimiento puede cambiar de fechas.
        $this->patch($this->url("/configuracion/unidades/{$a1->id}/mantenimiento"), ['maintenance' => true])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 reserva pendiente'));
        $this->patchJson("/api/reservations/{$r->id}/move", ['unit_id' => $a1->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-05'], $this->h)
            ->assertOk();

        $this->patch($this->url("/configuracion/unidades/{$a2->id}/mantenimiento"), ['maintenance' => false]);
        $this->postJson('/api/reservations', ['unit_id' => $a2->id, 'arrival' => '2027-05-01', 'departure' => '2027-05-03', 'holder_name' => 'X'], $this->h)
            ->assertCreated();
    }

    public function test_borrados_protegidos_y_orden(): void
    {
        $this->actingAs($this->a['user']);
        [$a1, $a2] = $this->a['units'];
        $type = $this->as(fn () => UnitType::first());

        $this->delete($this->url("/configuracion/tipologias/{$type->id}"))->assertSessionHas('error');
        $this->delete($this->url("/configuracion/unidades/{$a1->id}"))->assertSessionHas('error'); // tiene reservas
        $this->patch($this->url("/configuracion/unidades/{$a2->id}/orden"), ['direction' => 'up']);
        $this->assertSame(['A2', 'A1'], $this->as(fn () => $this->a['property']->units()->pluck('name')->all()));

        $this->delete($this->url("/configuracion/unidades/{$a2->id}"))->assertSessionHas('success');
        $this->assertSame(1, $this->as(fn () => Unit::count()));
    }

    public function test_no_se_tocan_unidades_ni_tipologias_de_otro_cliente(): void
    {
        $b = $this->makeTenantWithData('b');
        $this->actingAs($this->a['user']);
        $foreignType = $this->ctx()->run($b['tenant'], fn () => UnitType::first());

        $this->patch($this->url("/configuracion/unidades/{$b['units'][0]->id}/mantenimiento"), ['maintenance' => true])->assertNotFound();
        $this->put($this->url("/configuracion/tipologias/{$foreignType->id}"), ['name' => 'X', 'capacity' => 1, 'base_rate' => 1])->assertNotFound();
        $this->post($this->url("/configuracion/alojamientos/{$this->a['property']->id}/unidades"), ['unit_type_id' => $foreignType->id, 'names' => 'Z'])
            ->assertSessionHasErrors('unit_type_id');
    }
}
