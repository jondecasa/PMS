<?php

namespace Tests\Feature;

use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Cargos extra del folio: importes, anulación auditada, saldo y aislamiento. */
class FolioChargesTest extends TestCase
{
    private array $a;
    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        // Llega hoy, 2 noches a 100 € base (los viernes y sábados +20 %).
        $this->r = $this->ctx()->run($this->a['tenant'], fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => today()->toDateString(),
            'departure' => today()->addDays(2)->toDateString(),
            'holder_name' => 'Pierre Lefèvre',
        ]));
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    private function add(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->a['user'])->post($this->url("/reservations/{$this->r->id}/charges"), $data + [
            'category' => 'restauracion', 'concept' => 'Desayuno', 'quantity' => 1, 'unit_price' => 9,
        ]);
    }

    private function fresh(): Reservation
    {
        return $this->ctx()->run($this->a['tenant'], fn () => $this->r->fresh());
    }

    public function test_un_cargo_suma_al_saldo_con_su_iva_y_autor(): void
    {
        $this->add(['quantity' => 2])->assertSessionHas('success');

        $charge = $this->ctx()->run($this->a['tenant'], fn () => Charge::first());
        $this->assertSame('18.00', $charge->amount);
        $this->assertSame('10.00', $charge->vat_rate);
        $this->assertSame($this->a['user']->id, $charge->created_by);
        $this->assertSame('18.00', $this->fresh()->extras);

        $this->getJson($this->url("/reservations/{$this->r->id}"))
            ->assertJsonPath('balance', number_format((float) $this->r->total + 18, 2, '.', ''))
            ->assertJsonPath('charges.0.author', 'Recepción');
    }

    public function test_el_importe_se_redondea_a_centimos(): void
    {
        $this->add(['category' => 'minibar', 'concept' => 'Agua', 'quantity' => 1.5, 'unit_price' => 2.35]);

        $this->assertSame('3.53', $this->ctx()->run($this->a['tenant'], fn () => Charge::first()->amount));
    }

    public function test_anular_exige_motivo_no_borra_y_descuenta_del_saldo(): void
    {
        $this->add(['category' => 'parking', 'concept' => 'Parking', 'unit_price' => 12]);
        $this->add(['concept' => 'Cena', 'unit_price' => 22]);
        $parking = $this->ctx()->run($this->a['tenant'], fn () => Charge::where('concept', 'Parking')->first());

        $this->post($this->url("/charges/{$parking->id}/void"), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post($this->url("/charges/{$parking->id}/void"), ['reason' => 'No usó el parking'])->assertSessionHas('success');
        $this->post($this->url("/charges/{$parking->id}/void"), ['reason' => 'Otra vez'])->assertSessionHas('error');

        $this->ctx()->run($this->a['tenant'], function () use ($parking) {
            $this->assertSame(2, Charge::count()); // sigue existiendo
            $p = $parking->fresh();
            $this->assertNotNull($p->voided_at);
            $this->assertSame($this->a['user']->id, $p->voided_by);
            $this->assertSame('No usó el parking', $p->void_reason);
            $this->assertSame('22.00', $this->r->fresh()->extras);
        });
    }

    public function test_el_check_out_exige_pagar_tambien_los_extras(): void
    {
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$this->r->id}/checkin"), [
            'guests' => [[
                'first_name' => 'Pierre', 'last_name' => 'Lefèvre', 'document_type' => 'PASAPORTE', 'document_number' => '19AB12345',
                'nationality' => 'FR', 'birth_date' => '1980-05-02', 'sex' => 'M',
                'address' => '3 rue de Rivoli', 'postal_code' => '75001', 'country' => 'FR', 'municipality_name' => 'Paris', 'phone' => '+33600000000',
            ]],
            'signed' => true, 'payment' => 'card', // paga el alojamiento
        ])->assertSessionHas('checked_in');
        $this->add(['concept' => 'Cena', 'unit_price' => 22]);

        $this->post($this->url("/reservations/{$this->r->id}/checkout"))->assertSessionHas('error');
        $this->post($this->url("/reservations/{$this->r->id}/payment"), ['amount' => 22]);
        $this->post($this->url("/reservations/{$this->r->id}/checkout"))->assertSessionHas('success');
    }

    public function test_con_el_folio_cerrado_no_se_cargan_ni_anulan_extras(): void
    {
        $this->add(['concept' => 'Cena', 'unit_price' => 22]);
        $this->ctx()->run($this->a['tenant'], fn () => $this->r->fresh()->forceFill(['status' => Reservation::CHECKED_OUT])->save());
        $charge = $this->ctx()->run($this->a['tenant'], fn () => Charge::first());

        $this->add(['concept' => 'Desayuno'])->assertSessionHas('error');
        $this->post($this->url("/charges/{$charge->id}/void"), ['reason' => 'Error'])->assertSessionHas('error');
        $this->assertSame('22.00', $this->fresh()->extras);
    }

    public function test_valida_categoria_cantidad_y_precio(): void
    {
        $this->add(['category' => 'casino', 'quantity' => 0, 'unit_price' => -5])
            ->assertSessionHasErrors(['category', 'quantity', 'unit_price']);
    }

    public function test_otro_cliente_no_puede_cargar_ni_anular(): void
    {
        $this->add(['concept' => 'Cena', 'unit_price' => 22]);
        $charge = $this->ctx()->run($this->a['tenant'], fn () => Charge::first());
        $b = $this->makeTenantWithData('b');

        $this->actingAs($b['user'])->post($this->url("/reservations/{$this->r->id}/charges", 'b'), [
            'category' => 'otros', 'concept' => 'Intruso', 'quantity' => 1, 'unit_price' => 1,
        ])->assertNotFound();
        $this->actingAs($b['user'])->post($this->url("/charges/{$charge->id}/void", 'b'), ['reason' => 'Intruso'])->assertNotFound();

        $this->assertSame('22.00', $this->fresh()->extras);
    }
}
