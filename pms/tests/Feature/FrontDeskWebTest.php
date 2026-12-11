<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Guest;
use App\Modules\Reservations\Models\Reservation;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** La interfaz de recepción: acceso por subdominio y operaciones del día. */
class FrontDeskWebTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
    }

    private function url(string $slug, string $path): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    /** Reserva que llega hoy en la segunda unidad del cliente A. */
    private function arrivalToday(int $adults = 2): Reservation
    {
        return $this->ctx()->run($this->a['tenant'], fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => today()->toDateString(),
            'departure' => today()->addDays(2)->toDateString(),
            'holder_name' => 'Lucía Martín',
            'adults' => $adults,
        ]));
    }

    private function guest(string $name): array
    {
        return [
            'first_name' => $name, 'last_name' => 'Prueba', 'document_type' => 'DNI', 'document_number' => '48213765K',
            'nationality' => 'ES', 'birth_date' => '1988-04-12', 'document_issued_at' => '2021-06-03', 'sex' => 'F',
            'second_last_name' => 'Gómez', 'document_support' => 'BAA123456',
            'address' => 'C/ Mayor 1', 'postal_code' => '28013', 'country' => 'ES', 'municipality_code' => '28079', 'phone' => '600000000',
        ];
    }

    public function test_el_login_central_envia_al_subdominio_del_cliente(): void
    {
        Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 10]);
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);

        $this->post('http://pms.test/sign-in', ['slug' => 'a'])->assertRedirect('http://a.pms.test/login');
        $this->post('http://pms.test/sign-in', ['slug' => 'no-existe'])->assertSessionHasErrors('slug');
    }

    public function test_sin_cliente_en_el_navegador_se_vuelve_al_login_central(): void
    {
        $this->get('http://pms.test/today')->assertRedirect('http://pms.test/sign-in');
    }

    public function test_inicio_de_sesion_en_el_subdominio(): void
    {
        $this->post($this->url('a', '/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass'])
            ->assertRedirect($this->url('a', '/today'));
        $this->assertAuthenticated();
    }

    public function test_un_usuario_no_puede_entrar_en_el_subdominio_de_otro_cliente(): void
    {
        $this->makeTenantWithData('b');

        $this->post($this->url('b', '/login'), ['email' => 'recepcion@a.test', 'password' => 'secret-pass'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // Aunque llegara con una sesión de A, en el subdominio de B se le rechaza.
        $this->actingAs($this->a['user'])->get($this->url('b', '/today'))->assertForbidden();
    }

    public function test_la_pagina_hoy_muestra_las_llegadas_del_cliente(): void
    {
        $this->arrivalToday();

        $this->actingAs($this->a['user'])->get($this->url('a', '/today'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Today')
                ->has('arrivals', 1)
                ->where('arrivals.0.holder_name', 'Lucía Martín')
                ->where('tenant.slug', 'a'));
    }

    public function test_el_planning_solo_trae_datos_del_cliente(): void
    {
        $this->makeTenantWithData('b');

        $this->actingAs($this->a['user'])->get($this->url('a', '/planning?from=2027-02-27&days=14'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Planning')
                ->has('units', 2)
                ->has('reservations', 1)
                ->where('reservations.0.id', $this->a['reservation']->id));
    }

    public function test_check_in_registra_huespedes_cifrados_cobra_y_envia_el_parte(): void
    {
        $r = $this->arrivalToday();

        $this->actingAs($this->a['user'])
            ->post($this->url('a', "/reservations/{$r->id}/checkin"), [
                'guests' => [$this->guest('Lucía'), $this->guest('Javier')],
                'signed' => true,
                'payment' => 'card',
            ])
            ->assertRedirect()
            ->assertSessionHas('checked_in', $r->id);

        $this->ctx()->run($this->a['tenant'], function () use ($r) {
            $r->refresh();
            $this->assertSame(Reservation::CHECKED_IN, $r->status);
            $this->assertSame($r->total, $r->paid);
            $this->assertSame('sent', $r->ses_status); // cola sync en pruebas
            $this->assertNotNull($r->ses_reference);
            $this->assertSame(2, Guest::where('reservation_id', $r->id)->count());
            $this->assertSame('48213765K', Guest::where('reservation_id', $r->id)->first()->document_number);
        });
    }

    public function test_check_in_exige_firma_y_datos_completos(): void
    {
        $r = $this->arrivalToday();

        $this->actingAs($this->a['user'])
            ->post($this->url('a', "/reservations/{$r->id}/checkin"), [
                'guests' => [['first_name' => 'Lucía']],
                'payment' => 'card',
            ])
            ->assertSessionHasErrors(['signed', 'guests.0.birth_date', 'guests.0.address', 'guests.0.postal_code']);
    }

    public function test_no_se_puede_hacer_check_in_de_una_llegada_futura(): void
    {
        $this->actingAs($this->a['user'])
            ->post($this->url('a', "/reservations/{$this->a['reservation']->id}/checkin"), [
                'guests' => [$this->guest('Ana')], 'signed' => true, 'payment' => 'later',
            ])
            ->assertSessionHas('error');
    }

    public function test_check_out_exige_saldo_cero_y_deja_la_unidad_por_limpiar(): void
    {
        $r = $this->arrivalToday();
        $this->actingAs($this->a['user'])->post($this->url('a', "/reservations/{$r->id}/checkin"), [
            'guests' => [$this->guest('Lucía'), $this->guest('Javier')], 'signed' => true, 'payment' => 'later',
        ]);

        $this->post($this->url('a', "/reservations/{$r->id}/checkout"))->assertSessionHas('error');

        $this->post($this->url('a', "/reservations/{$r->id}/payment"), ['amount' => $r->total])->assertSessionHas('success');
        $this->post($this->url('a', "/reservations/{$r->id}/checkout"))->assertSessionHas('success');

        $this->ctx()->run($this->a['tenant'], function () use ($r) {
            $this->assertSame(Reservation::CHECKED_OUT, $r->fresh()->status);
            $this->assertSame('dirty', $r->fresh()->unit->housekeeping_status);
        });
    }

    public function test_mover_en_el_planning_ofrece_deshacer(): void
    {
        $r = $this->a['reservation'];

        $this->actingAs($this->a['user'])
            ->patch($this->url('a', "/reservations/{$r->id}/move"), ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-02', 'departure' => '2027-03-05'])
            ->assertSessionHas('undo', ['id' => $r->id, 'unit_id' => $this->a['units'][0]->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-04']);
    }

    public function test_el_detalle_de_una_reserva_de_otro_cliente_no_existe(): void
    {
        $b = $this->makeTenantWithData('b');

        $this->actingAs($this->a['user'])->getJson($this->url('a', "/reservations/{$b['reservation']->id}"))->assertNotFound();
        $this->actingAs($this->a['user'])->getJson($this->url('a', "/reservations/{$this->a['reservation']->id}"))
            ->assertOk()
            ->assertJsonPath('balance', '300.00')
            ->assertJsonMissingPath('guests.0.document_number');
    }
}
