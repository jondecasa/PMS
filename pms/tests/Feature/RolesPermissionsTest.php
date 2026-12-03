<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Matriz de roles: qué puede hacer cada uno en sus alojamientos (web y API). */
class RolesPermissionsTest extends TestCase
{
    private array $a;
    /** @var array<string, User> */
    private array $u = [];
    private Reservation $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        $this->ctx()->run($this->a['tenant'], function () {
            foreach (['gerente', 'recepcion', 'limpieza', 'contabilidad'] as $role) {
                $this->u[$role] = User::create(['name' => ucfirst($role), 'email' => "rol-{$role}@a.test", 'password' => 'secret-pass', 'role' => $role, 'all_properties' => true]);
            }
            $this->today = app(CreateReservation::class)->handle([
                'unit_id' => $this->a['units'][1]->id, 'arrival' => today()->toDateString(),
                'departure' => today()->addDays(2)->toDateString(), 'holder_name' => 'Lucía Martín',
            ]);
        });
        $this->u['propietario'] = $this->a['user'];
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    public function test_cada_rol_entra_en_su_pagina_de_inicio(): void
    {
        $expected = ['propietario' => '/hoy', 'gerente' => '/hoy', 'recepcion' => '/hoy', 'limpieza' => '/limpieza', 'contabilidad' => '/facturas'];
        foreach ($expected as $role => $home) {
            $this->post($this->url('/login'), ['email' => $this->u[$role]->email, 'password' => 'secret-pass'])
                ->assertRedirect($this->url($home));
            $this->post($this->url('/logout'));
        }
    }

    public function test_limpieza_solo_ve_el_tablero_y_sin_datos_de_huespedes(): void
    {
        $this->actingAs($this->u['limpieza']);

        $this->get($this->url('/hoy'))->assertForbidden();
        $this->get($this->url('/planning'))->assertForbidden();
        $this->getJson($this->url("/reservas/{$this->today->id}"))->assertForbidden();
        $this->get($this->url('/facturas'))->assertForbidden();

        $res = $this->get($this->url('/limpieza'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Housekeeping')->has('units', 2)
                ->where('units.1.arrival_today', true)
                ->where('auth.permissions', ['housekeeping']));
        $this->assertStringNotContainsString('Lucía', $res->getContent());
        $this->assertStringNotContainsString('Titular a', $res->getContent());

        $this->patch($this->url("/unidades/{$this->a['units'][0]->id}/limpieza"), ['status' => 'dirty'])->assertRedirect();
    }

    public function test_recepcion_opera_pero_no_rectifica_ni_anula_facturas(): void
    {
        $this->actingAs($this->u['recepcion']);
        $r = $this->a['reservation'];

        $this->get($this->url('/hoy'))->assertOk();
        $this->post($this->url("/reservas/{$r->id}/cargos"), ['category' => 'otros', 'concept' => 'Toalla', 'quantity' => 1, 'unit_price' => 3])->assertSessionHas('success');
        $this->post($this->url("/reservas/{$r->id}/facturar"), ['type' => 'F2'])->assertSessionHas('invoice');
        $invoiceId = session('invoice');

        $this->get($this->url("/facturas/{$invoiceId}"))->assertOk();
        $this->post($this->url("/facturas/{$invoiceId}/rectificar"), ['reason' => 'Prueba de permisos'])->assertForbidden();
        $this->post($this->url("/facturas/{$invoiceId}/anular"), ['reason' => 'Prueba de permisos'])->assertForbidden();
        $this->get($this->url('/configuracion'))->assertForbidden();
    }

    public function test_gerente_rectifica_pero_no_configura(): void
    {
        $inv = $this->ctx()->run($this->a['tenant'], fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->actingAs($this->u['gerente']);

        $this->post($this->url("/facturas/{$inv->id}/rectificar"), ['reason' => 'Corrección de importe'])->assertRedirect();
        $this->get($this->url('/configuracion'))->assertForbidden();
    }

    public function test_contabilidad_solo_facturas(): void
    {
        $inv = $this->ctx()->run($this->a['tenant'], fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->actingAs($this->u['contabilidad']);

        $this->get($this->url('/facturas'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('invoices', 1));
        $this->get($this->url("/facturas/{$inv->id}"))->assertOk();
        $this->post($this->url("/facturas/{$inv->id}/anular"), ['reason' => 'Emitida por error'])->assertSessionHas('success');

        $this->get($this->url('/hoy'))->assertForbidden();
        $this->post($this->url('/reservas'), [
            'unit_id' => $this->a['units'][0]->id, 'arrival' => today()->addDays(30)->toDateString(), 'departure' => today()->addDays(31)->toDateString(),
            'holder_name' => 'X', 'adults' => 1, 'channel' => 'direct',
        ])->assertForbidden();
        $this->patch($this->url("/unidades/{$this->a['units'][0]->id}/limpieza"), ['status' => 'dirty'])->assertForbidden();
    }

    public function test_la_api_aplica_los_mismos_permisos(): void
    {
        $token = $this->tokenFor($this->u['limpieza'], $this->a['tenant']);
        $h = ['X-Tenant' => 'a', 'Authorization' => "Bearer {$token}"];

        $this->getJson('/api/me', $h)->assertOk()->assertJsonPath('permissions', ['housekeeping']);
        $this->getJson('/api/planning', $h)->assertForbidden();
        $this->getJson("/api/reservations/{$this->today->id}", $h)->assertForbidden();
    }

    public function test_el_propietario_siempre_ve_todos_los_alojamientos(): void
    {
        $this->actingAs($this->a['user'])->post($this->url('/configuracion/equipo'), [
            'name' => 'Socio', 'email' => 'socio@a.test', 'password' => 'una-clave-larga', 'role' => 'propietario',
            'all_properties' => false, 'property_ids' => [$this->a['property']->id],
        ])->assertSessionHasNoErrors();

        $this->ctx()->run($this->a['tenant'], fn () => $this->assertTrue(User::where('email', 'socio@a.test')->first()->all_properties));
    }

    public function test_un_rol_desconocido_no_tiene_permisos(): void
    {
        $odd = $this->ctx()->run($this->a['tenant'], fn () => User::create(['name' => 'Raro', 'email' => 'raro@a.test', 'password' => 'secret-pass', 'role' => 'inventado', 'all_properties' => true]));

        $this->actingAs($odd)->get($this->url('/'))->assertRedirect('/sin-acceso');
        $this->get($this->url('/hoy'))->assertForbidden();
    }
}
