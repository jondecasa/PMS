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
        $expected = ['propietario' => '/today', 'gerente' => '/today', 'recepcion' => '/today', 'limpieza' => '/housekeeping', 'contabilidad' => '/invoices'];
        foreach ($expected as $role => $home) {
            $this->post($this->url('/login'), ['email' => $this->u[$role]->email, 'password' => 'secret-pass'])
                ->assertRedirect($this->url($home));
            $this->post($this->url('/logout'));
        }
    }

    public function test_limpieza_solo_ve_el_tablero_y_sin_datos_de_huespedes(): void
    {
        $this->actingAs($this->u['limpieza']);

        $this->get($this->url('/today'))->assertForbidden();
        $this->get($this->url('/planning'))->assertForbidden();
        $this->getJson($this->url("/reservations/{$this->today->id}"))->assertForbidden();
        $this->get($this->url('/invoices'))->assertForbidden();

        $res = $this->get($this->url('/housekeeping'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Housekeeping')->has('units', 2)
                ->where('units.1.arrival_today', true)
                ->where('auth.permissions', ['housekeeping']));
        $this->assertStringNotContainsString('Lucía', $res->getContent());
        $this->assertStringNotContainsString('Titular a', $res->getContent());

        $this->patch($this->url("/units/{$this->a['units'][0]->id}/housekeeping"), ['status' => 'dirty'])->assertRedirect();
    }

    public function test_recepcion_opera_pero_no_rectifica_ni_anula_facturas(): void
    {
        $this->actingAs($this->u['recepcion']);
        $r = $this->a['reservation'];

        $this->get($this->url('/today'))->assertOk();
        $this->post($this->url("/reservations/{$r->id}/charges"), ['category' => 'otros', 'concept' => 'Toalla', 'quantity' => 1, 'unit_price' => 3])->assertSessionHas('success');
        $this->post($this->url("/reservations/{$r->id}/invoice"), ['type' => 'F2'])->assertSessionHas('invoice');
        $invoiceId = session('invoice');

        $this->get($this->url("/invoices/{$invoiceId}"))->assertOk();
        $this->post($this->url("/invoices/{$invoiceId}/rectify"), ['reason' => 'Prueba de permisos'])->assertForbidden();
        $this->post($this->url("/invoices/{$invoiceId}/void"), ['reason' => 'Prueba de permisos'])->assertForbidden();
        $this->get($this->url('/settings'))->assertForbidden();
    }

    public function test_gerente_rectifica_pero_no_configura(): void
    {
        $inv = $this->ctx()->run($this->a['tenant'], fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->actingAs($this->u['gerente']);

        $this->post($this->url("/invoices/{$inv->id}/rectify"), ['reason' => 'Corrección de importe'])->assertRedirect();
        $this->get($this->url('/settings'))->assertForbidden();
    }

    public function test_contabilidad_solo_facturas(): void
    {
        $inv = $this->ctx()->run($this->a['tenant'], fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->actingAs($this->u['contabilidad']);

        $this->get($this->url('/invoices'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('invoices', 1));
        $this->get($this->url("/invoices/{$inv->id}"))->assertOk();
        $this->post($this->url("/invoices/{$inv->id}/void"), ['reason' => 'Emitida por error'])->assertSessionHas('success');

        $this->get($this->url('/today'))->assertForbidden();
        $this->post($this->url('/reservations'), [
            'unit_id' => $this->a['units'][0]->id, 'arrival' => today()->addDays(30)->toDateString(), 'departure' => today()->addDays(31)->toDateString(),
            'holder_name' => 'X', 'adults' => 1, 'channel' => 'direct',
        ])->assertForbidden();
        $this->patch($this->url("/units/{$this->a['units'][0]->id}/housekeeping"), ['status' => 'dirty'])->assertForbidden();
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
        $this->actingAs($this->a['user'])->post($this->url('/settings/team'), [
            'name' => 'Socio', 'email' => 'socio@a.test', 'password' => 'una-clave-larga', 'role' => 'propietario',
            'all_properties' => false, 'property_ids' => [$this->a['property']->id],
        ])->assertSessionHasNoErrors();

        $this->ctx()->run($this->a['tenant'], fn () => $this->assertTrue(User::where('email', 'socio@a.test')->first()->all_properties));
    }

    public function test_un_rol_desconocido_no_tiene_permisos(): void
    {
        $odd = $this->ctx()->run($this->a['tenant'], fn () => User::create(['name' => 'Raro', 'email' => 'raro@a.test', 'password' => 'secret-pass', 'role' => 'inventado', 'all_properties' => true]));

        $this->actingAs($odd)->get($this->url('/'))->assertRedirect('/no-access');
        $this->get($this->url('/today'))->assertForbidden();
    }
}
