<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Cash\Models\CashShift;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Cierre de caja por turno y usuario: apertura, cobros del turno, entradas y salidas, cierre con recuento y descuadre. */
class CashShiftTest extends TestCase
{
    private array $a;
    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        $this->a = $this->makeTenantWithData('a');
        $this->actingAs($this->a['user']);
        $this->r = $this->a['reservation'];
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function pay(float $amount, string $method = 'cash'): \Illuminate\Testing\TestResponse
    {
        return $this->post($this->url("/reservas/{$this->r->id}/cobro"), ['amount' => $amount, 'method' => $method]);
    }

    private function shift(): CashShift
    {
        return $this->in(fn () => CashShift::latest('opened_at')->firstOrFail());
    }

    public function test_turno_completo_con_descuadre(): void
    {
        $this->post($this->url('/caja/abrir'), ['property_id' => $this->a['property']->id, 'opening_float' => 150])->assertSessionHas('success');
        // Una segunda apertura en el mismo alojamiento: no.
        $this->post($this->url('/caja/abrir'), ['property_id' => $this->a['property']->id, 'opening_float' => 10])->assertSessionHas('error');
        $shift = $this->shift();

        $this->pay(100)->assertSessionHas('success');
        $this->pay(80, 'card');
        $this->post($this->url("/caja/{$shift->id}/movimientos"), ['type' => 'out', 'amount' => 50, 'concept' => 'A la caja fuerte'])->assertSessionHas('success');
        $this->post($this->url("/caja/{$shift->id}/movimientos"), ['type' => 'in', 'amount' => 5, 'concept' => 'Cambio'])->assertSessionHas('success');
        $this->assertSame(2, $this->in(fn () => Payment::where('cash_shift_id', $shift->id)->count()));

        $this->get($this->url('/caja'))->assertInertia(fn ($p) => $p->component('Cash')
            ->where('open.0.summary.expected_cash', '205.00') // 150 + 100 − 50 + 5
            ->where('open.0.summary.totals.card', '80.00')
            ->has('open.0.payments', 2)->has('open.0.movements', 2));

        // Recuento por billetes y monedas: 4 × 50 + 2 × 2 = 204 → falta 1 €.
        $this->post($this->url("/caja/{$shift->id}/cerrar"), ['count_detail' => ['50' => 4, '2' => 2, '0.50' => 0], 'counted_card' => 80, 'notes' => 'Falta un euro'])
            ->assertRedirect('/caja?turno='.$shift->id)->assertSessionHas('error');
        $s = $this->shift();
        $this->assertSame(['205.00', '204.00', '-1.00', '80.00'], [(string) $s->expected_cash, (string) $s->counted_cash, (string) $s->difference, (string) $s->counted_card]);
        $this->assertSame(['50' => 4, '2' => 2], $s->count_detail);
        $this->assertSame('80.00', $s->totals['card']);

        // Cerrada: ni movimientos ni otro cierre; los cobros nuevos ya no van al turno.
        $this->post($this->url("/caja/{$shift->id}/movimientos"), ['type' => 'in', 'amount' => 5, 'concept' => 'X'])->assertSessionHas('error');
        $this->post($this->url("/caja/{$shift->id}/cerrar"), ['counted_cash' => 205])->assertSessionHas('error');
        $this->pay(10);
        $this->assertSame([2, 1], [$this->in(fn () => Payment::where('cash_shift_id', $shift->id)->count()), $this->in(fn () => Payment::whereNull('cash_shift_id')->where('amount', 10)->count())]);

        // Informe Z del turno y fondo sugerido para el siguiente.
        $this->get($this->url('/caja?turno='.$shift->id))->assertInertia(fn ($p) => $p->where('detail.difference', '-1.00')->where('properties.0.suggested_float', '204.00'));
    }

    public function test_cobrar_en_efectivo_exige_caja_abierta_si_el_alojamiento_lo_pide(): void
    {
        $this->pay(10)->assertSessionHas('success'); // por defecto, no hace falta
        $this->put($this->url('/caja/ajustes/'.$this->a['property']->id), ['require_cash_shift' => true])->assertSessionHas('success');
        $this->pay(10)->assertSessionHas('error');
        $this->pay(10, 'card')->assertSessionHas('success'); // con tarjeta, sí
        $this->post($this->url('/caja/abrir'), ['property_id' => $this->a['property']->id, 'opening_float' => 0]);
        $this->pay(10)->assertSessionHas('success');
    }

    public function test_cada_uno_ve_su_caja_y_el_gerente_todas(): void
    {
        $this->post($this->url('/caja/abrir'), ['property_id' => $this->a['property']->id, 'opening_float' => 100]);
        $shift = $this->shift();

        $clerk = $this->in(fn () => User::factory()->create(['tenant_id' => $this->a['tenant']->id, 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($clerk);
        $this->get($this->url('/caja'))->assertInertia(fn ($p) => $p->has('open', 0)->where('manager', false));
        $this->get($this->url('/caja?turno='.$shift->id))->assertNotFound();
        $this->post($this->url("/caja/{$shift->id}/cerrar"), ['counted_cash' => 100])->assertNotFound();
        $this->put($this->url('/caja/ajustes/'.$this->a['property']->id), ['require_cash_shift' => true])->assertForbidden();

        // Su propio turno: lo abre y lo cierra cuadrado.
        $this->post($this->url('/caja/abrir'), ['property_id' => $this->a['property']->id, 'opening_float' => 20])->assertSessionHas('success');
        $own = $this->in(fn () => CashShift::where('user_id', $clerk->id)->firstOrFail());
        $this->post($this->url("/caja/{$own->id}/cerrar"), ['counted_cash' => 20])->assertSessionHas('success');

        // El propietario ve los dos y puede cerrar el ajeno.
        $this->actingAs($this->a['user']);
        $this->get($this->url('/caja'))->assertInertia(fn ($p) => $p->has('open', 1)->has('history', 1)->where('manager', true));
    }

    public function test_otro_inquilino_no_ve_el_turno(): void
    {
        $this->post($this->url('/caja/abrir'), ['property_id' => $this->a['property']->id, 'opening_float' => 100]);
        $shift = $this->shift();
        $b = $this->makeTenantWithData('b');
        $this->actingAs($b['user']);
        $this->post("http://b.pms.test/caja/{$shift->id}/cerrar", ['counted_cash' => 1])->assertNotFound();
        $this->post('http://b.pms.test/caja/abrir', ['property_id' => $this->a['property']->id, 'opening_float' => 1])->assertNotFound();
    }
}
