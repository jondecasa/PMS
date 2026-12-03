<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Un cliente con dos sociedades y dos alojamientos (casa rural y
 * apartamentos) gestionados juntos, y permisos por alojamiento.
 */
class MultiPropertyTest extends TestCase
{
    private array $a;
    private Property $apts;
    private Unit $aptUnit;
    private Reservation $aptRes;
    private User $aptsOnly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // alojamiento 1 con su sociedad y una reserva

        $this->ctx()->run($this->a['tenant'], function () {
            $entity = LegalEntity::create(['name' => 'Apartamentos SL', 'tax_id' => 'B99887766']);
            $this->apts = Property::create(['name' => 'Apartamentos', 'type' => 'apartamentos', 'legal_entity_id' => $entity->id]);
            $type = \App\Modules\Properties\Models\UnitType::create(['name' => 'Apto', 'capacity' => 4, 'base_rate' => 120]);
            $this->aptUnit = $this->apts->units()->create(['unit_type_id' => $type->id, 'name' => 'Apto 1']);
            $this->aptRes = app(CreateReservation::class)->handle([
                'unit_id' => $this->aptUnit->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Huésped apartamento',
            ]);
            $this->aptsOnly = User::create(['name' => 'Recepción aptos', 'email' => 'aptos@a.test', 'password' => 'secret-pass', 'role' => 'recepcion']);
            $this->aptsOnly->syncProperties([$this->apts->id]);
        });
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    public function test_el_propietario_ve_los_dos_alojamientos_juntos(): void
    {
        $this->actingAs($this->a['user'])->get($this->url('/planning?from=2027-02-27&days=14'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('properties', 2)
                ->has('reservations', 2)
                ->has('units', 3)
                ->where('selected_property', null));
    }

    public function test_el_propietario_puede_filtrar_un_alojamiento(): void
    {
        $this->actingAs($this->a['user'])->post($this->url('/alojamiento'), ['property' => $this->apts->id])->assertRedirect();

        $this->get($this->url('/planning?from=2027-02-27&days=14'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected_property', $this->apts->id)
                ->has('properties', 1)          // lo que muestra el planning
                ->has('user_properties', 2)     // el selector sigue ofreciendo los dos
                ->has('reservations', 1)
                ->where('reservations.0.id', $this->aptRes->id));

        $this->post($this->url('/alojamiento'), ['property' => 'all']);
        $this->get($this->url('/planning?from=2027-02-27&days=14'))->assertInertia(fn (Assert $page) => $page->has('reservations', 2));
    }

    public function test_un_usuario_restringido_solo_ve_su_alojamiento(): void
    {
        $this->actingAs($this->aptsOnly)->get($this->url('/planning?from=2027-02-27&days=14'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('properties', 1)
                ->where('properties.0.id', $this->apts->id)
                ->has('reservations', 1)
                ->where('auth.is_admin', false));

        $this->get($this->url('/hoy'))->assertInertia(fn (Assert $page) => $page->has('units', 1));
    }

    public function test_un_usuario_restringido_no_accede_a_reservas_unidades_ni_cargos_del_otro_alojamiento(): void
    {
        $other = $this->a['reservation']; // de la casa rural
        $this->actingAs($this->aptsOnly);

        $this->getJson($this->url("/reservas/{$other->id}"))->assertNotFound();
        $this->post($this->url("/reservas/{$other->id}/cargos"), ['category' => 'otros', 'concept' => 'x', 'quantity' => 1, 'unit_price' => 1])->assertNotFound();
        $this->patch($this->url("/unidades/{$this->a['units'][0]->id}/limpieza"), ['status' => 'dirty'])->assertNotFound();
        $this->post($this->url('/reservas'), [
            'unit_id' => $this->a['units'][1]->id, 'arrival' => today()->addDay()->toDateString(), 'departure' => today()->addDays(2)->toDateString(),
            'holder_name' => 'Intruso', 'adults' => 1, 'channel' => 'direct',
        ])->assertNotFound();
        $this->post($this->url('/alojamiento'), ['property' => $this->a['property']->id])->assertNotFound();

        // En el suyo, sí.
        $this->getJson($this->url("/reservas/{$this->aptRes->id}"))->assertOk()->assertJsonPath('property.name', 'Apartamentos');
    }

    public function test_la_api_tambien_respeta_los_alojamientos_del_usuario(): void
    {
        $token = $this->tokenFor($this->aptsOnly, $this->a['tenant']);
        $h = ['X-Tenant' => 'a', 'Authorization' => "Bearer {$token}"];

        $this->getJson('/api/planning?from=2027-02-27&days=14', $h)->assertOk()->assertJsonCount(1, 'reservations');
        $this->getJson('/api/planning?property_id='.$this->a['property']->id, $h)->assertNotFound();
        $this->getJson("/api/reservations/{$this->a['reservation']->id}", $h)->assertNotFound();
    }

    public function test_no_se_puede_mover_una_reserva_a_otro_alojamiento(): void
    {
        $this->actingAs($this->a['user'])
            ->patch($this->url("/reservas/{$this->a['reservation']->id}/mover"), [
                'unit_id' => $this->aptUnit->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-04',
            ])
            ->assertSessionHas('error', 'No se puede mover una reserva a otro alojamiento: cancélala y créala allí.');
    }

    public function test_solo_el_administrador_gestiona_la_configuracion(): void
    {
        $this->actingAs($this->aptsOnly)->get($this->url('/configuracion'))->assertForbidden();
        $this->actingAs($this->a['user'])->get($this->url('/configuracion'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings')->has('entities', 2)->has('properties', 2)->has('users', 2));
    }

    public function test_alta_de_sociedad_alojamiento_unidades_y_usuario_con_acceso(): void
    {
        $this->actingAs($this->a['user']);

        $this->post($this->url('/configuracion/sociedades'), ['name' => 'Camping SL', 'tax_id' => 'B55443322'])->assertSessionHasNoErrors();
        $this->post($this->url('/configuracion/sociedades'), ['name' => 'Repetida', 'tax_id' => 'B55443322'])->assertSessionHasErrors('tax_id');
        $entity = $this->ctx()->run($this->a['tenant'], fn () => LegalEntity::where('tax_id', 'B55443322')->first());

        $this->post($this->url('/configuracion/alojamientos'), ['name' => 'Camping Río', 'type' => 'camping', 'legal_entity_id' => $entity->id])->assertSessionHasNoErrors();
        $camping = $this->ctx()->run($this->a['tenant'], fn () => Property::where('name', 'Camping Río')->first());

        $this->post($this->url('/configuracion/tipologias'), ['name' => 'Parcela', 'capacity' => 4, 'base_rate' => 30])->assertSessionHasNoErrors();
        $type = $this->ctx()->run($this->a['tenant'], fn () => \App\Modules\Properties\Models\UnitType::where('name', 'Parcela')->first());
        $this->post($this->url("/configuracion/alojamientos/{$camping->id}/unidades"), [
            'unit_type_id' => $type->id, 'names' => 'P1, P2, P3, P3',
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->ctx()->run($this->a['tenant'], fn () => $camping->units()->count()));

        $this->post($this->url('/configuracion/equipo'), [
            'name' => 'Recepción camping', 'email' => 'camping@a.test', 'password' => 'una-clave-larga', 'role' => 'recepcion',
            'all_properties' => false, 'property_ids' => [$camping->id],
        ])->assertSessionHasNoErrors();

        $this->ctx()->run($this->a['tenant'], function () use ($camping) {
            $u = User::where('email', 'camping@a.test')->first();
            $this->assertFalse($u->all_properties);
            $this->assertSame([$camping->id], $u->properties()->pluck('properties.id')->all());
        });
    }

    public function test_no_se_pueden_usar_sociedades_ni_alojamientos_de_otro_cliente(): void
    {
        $b = $this->makeTenantWithData('b');
        $foreignEntity = $this->ctx()->run($b['tenant'], fn () => LegalEntity::first());
        $this->actingAs($this->a['user']);

        $this->post($this->url('/configuracion/alojamientos'), ['name' => 'Cruce', 'type' => 'hotel', 'legal_entity_id' => $foreignEntity->id])
            ->assertSessionHasErrors('legal_entity_id');
        $this->post($this->url('/configuracion/equipo'), [
            'name' => 'X', 'email' => 'x@a.test', 'password' => 'una-clave-larga', 'role' => 'recepcion',
            'all_properties' => false, 'property_ids' => [$b['property']->id],
        ])->assertSessionHasErrors('property_ids.0');
        $this->put($this->url("/configuracion/alojamientos/{$b['property']->id}"), ['name' => 'Robado'])->assertNotFound();
    }

    public function test_un_usuario_nuevo_sin_alojamientos_no_ve_nada(): void
    {
        $nobody = $this->ctx()->run($this->a['tenant'], fn () => User::create(['name' => 'Nuevo', 'email' => 'nuevo@a.test', 'password' => 'secret-pass']));

        $this->actingAs($nobody)->get($this->url('/planning'))->assertInertia(fn (Assert $page) => $page->has('properties', 0)->has('reservations', 0));
    }

    public function test_siempre_queda_un_administrador(): void
    {
        $this->actingAs($this->a['user'])->put($this->url("/configuracion/equipo/{$this->a['user']->id}"), [
            'name' => 'Recepción', 'email' => 'recepcion@a.test', 'role' => 'recepcion', 'all_properties' => true,
        ])->assertSessionHas('error');
    }
}
