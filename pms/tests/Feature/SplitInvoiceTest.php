<?php

namespace Tests\Feature;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Dividir la cuenta: varias facturas de una sola reserva (la empresa paga el alojamiento y el huésped los extras). */
class SplitInvoiceTest extends TestCase
{
    private array $a;
    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        $this->a = $this->makeTenantWithData('a');
        $this->actingAs($this->a['user']);
        // Reserva del fixture: A1, 1–4 de marzo, 300 €. Dos extras: cena 40 € y parking 24 €.
        $this->r = $this->a['reservation'];
        $this->charge('Cena', 'restauracion', 40);
        $this->charge('Parking', 'parking', 24);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function charge(string $concept, string $category, float $price): void
    {
        $this->post($this->url("/reservations/{$this->r->id}/charges"), ['category' => $category, 'concept' => $concept, 'quantity' => 1, 'unit_price' => $price])->assertSessionHas('success');
    }

    private function chargeId(string $concept): string
    {
        return $this->in(fn () => Charge::where('concept', $concept)->value('id'));
    }

    private function fresh(): Reservation
    {
        return $this->in(fn () => Reservation::findOrFail($this->r->id));
    }

    public function test_empresa_paga_el_alojamiento_y_el_huesped_los_extras(): void
    {
        $total = (string) $this->r->total;

        // 1. La empresa: solo el alojamiento, factura completa con su NIF.
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), [
            'type' => 'F1', 'customer_name' => 'Acme SL', 'customer_tax_id' => 'B12345678', 'split' => true, 'stay' => true, 'charges' => [],
        ])->assertSessionHas('success');
        $company = $this->in(fn () => Invoice::with('lines')->latest('created_at')->firstOrFail());
        $this->assertSame([$total, 1, 'Acme SL'], [(string) $company->total, $company->lines->count(), $company->customer_name]);
        $this->assertSame([$company->id, null], [$this->fresh()->stay_invoice_id, $this->fresh()->invoice_id]); // la ficha sigue abierta

        // Mientras tanto, se pueden seguir cargando extras.
        $this->charge('Minibar', 'minibar', 6);
        $this->getJson($this->url("/reservations/{$this->r->id}"))->assertJsonPath('can_invoice', true)
            ->assertJsonPath('pending_total', '70.00')->assertJsonPath('stay_invoice_id', $company->id)->assertJsonCount(1, 'invoices');

        // El alojamiento ya facturado no se puede volver a meter en otra factura.
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2', 'split' => true, 'stay' => true, 'charges' => []])->assertSessionHas('error');

        // 2. El huésped: los extras (todo lo pendiente). Con eso la ficha se cierra.
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2'])->assertSessionHas('success');
        $guest = $this->in(fn () => Invoice::with('lines')->where('id', '!=', $company->id)->firstOrFail());
        $this->assertSame(['70.00', 3], [(string) $guest->total, $guest->lines->count()]);
        $this->assertStringContainsString('Consumos y servicios', $guest->description);
        $this->assertSame($guest->id, $this->fresh()->invoice_id);
        $this->assertSame(0, $this->in(fn () => Charge::whereNull('invoice_id')->count()));

        // Cerrada: ni cargos nuevos ni otra factura.
        $this->post($this->url("/reservations/{$this->r->id}/charges"), ['category' => 'otros', 'concept' => 'X', 'quantity' => 1, 'unit_price' => 5])->assertSessionHas('error');
        $this->getJson($this->url("/reservations/{$this->r->id}"))->assertJsonPath('can_invoice', false);
    }

    public function test_cargos_elegidos_y_su_anulacion(): void
    {
        $cena = $this->chargeId('Cena');
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2', 'split' => true, 'stay' => false, 'charges' => [$cena]])->assertSessionHas('success');
        $inv = $this->in(fn () => Invoice::firstOrFail());
        $this->assertSame(['40.00', $inv->id, null], [(string) $inv->total, $this->in(fn () => Charge::find($cena)->invoice_id), $this->fresh()->stay_invoice_id]);

        // Un cargo facturado no se anula; uno sin facturar, sí.
        $this->post($this->url("/charges/{$cena}/void"), ['reason' => 'Error'])->assertSessionHas('error');
        $this->post($this->url('/charges/'.$this->chargeId('Parking').'/void'), ['reason' => 'Error'])->assertSessionHas('success');

        // Nada elegido, o un cargo ya facturado o anulado: error.
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2', 'split' => true, 'stay' => false, 'charges' => []])->assertSessionHas('error');
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2', 'split' => true, 'stay' => false, 'charges' => [$cena]])->assertSessionHas('error');
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2', 'split' => true, 'stay' => false, 'charges' => [$this->chargeId('Parking')]])->assertSessionHas('error');
    }

    public function test_la_rectificativa_libera_solo_su_parte(): void
    {
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2', 'split' => true, 'stay' => true, 'charges' => []]);
        $stayInv = $this->in(fn () => Invoice::firstOrFail());
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2']); // los extras: ficha cerrada
        $extrasInv = $this->in(fn () => Invoice::whereKeyNot($stayInv->id)->firstOrFail());
        $this->assertSame($extrasInv->id, $this->fresh()->invoice_id);

        // Se rectifica la del alojamiento: la ficha se reabre y solo el alojamiento vuelve a estar pendiente.
        $this->post($this->url("/invoices/{$stayInv->id}/rectify"), ['reason' => 'Cambio de titular'])->assertRedirect();
        $r = $this->fresh();
        $this->assertSame([null, null], [$r->invoice_id, $r->stay_invoice_id]);
        $this->assertSame(2, $this->in(fn () => Charge::where('invoice_id', $extrasInv->id)->count()));
        $this->getJson($this->url("/reservations/{$this->r->id}"))->assertJsonPath('pending_total', (string) $r->total)->assertJsonPath('can_invoice', true);

        // Se vuelve a facturar el alojamiento a nombre de la empresa y la ficha queda cerrada otra vez.
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F1', 'customer_name' => 'Acme SL', 'customer_tax_id' => 'B12345678'])->assertSessionHas('success');
        $this->assertNotNull($this->fresh()->invoice_id);
        $this->assertSame(1, $this->in(fn () => Invoice::where('customer_name', 'Acme SL')->count()));
    }

    public function test_sin_dividir_sigue_siendo_una_factura_con_todo(): void
    {
        $this->post($this->url("/reservations/{$this->r->id}/invoice"), ['type' => 'F2'])->assertSessionHas('success');
        $inv = $this->in(fn () => Invoice::with('lines')->firstOrFail());
        $this->assertSame(3, $inv->lines->count());
        $r = $this->fresh();
        $this->assertSame([$inv->id, $inv->id], [$r->invoice_id, $r->stay_invoice_id]);
        $this->assertStringStartsWith('Alojamiento en', $inv->description);
    }
}
