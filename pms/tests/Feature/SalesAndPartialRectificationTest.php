<?php

namespace Tests\Feature;

use App\Modules\Cash\Models\CashMovement;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\Verifactu\Chain;
use App\Modules\Invoicing\Verifactu\Envelope;
use App\Modules\Reservations\Actions\Folio;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Facturas de venta sin reserva (TPV) y rectificativas parciales. */
class SalesAndPartialRectificationTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        // NIF de 9 caracteres, para validar contra el esquema de la AEAT.
        $this->as(fn () => $this->a['property']->legalEntity()->first()->update(['tax_id' => 'B12345674']));
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function sale(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->a['user'])->post($this->url('/invoices'), [
            'property_id' => $this->a['property']->id, 'type' => 'F2',
            'lines' => [
                ['description' => 'Café con leche', 'quantity' => 2, 'unit_price' => 1.80, 'category' => 'restauracion'],
                ['description' => 'Toalla de playa', 'quantity' => 1, 'unit_price' => 12.10, 'category' => 'otros'],
            ],
            ...$extra,
        ]);
    }

    public function test_pantalla_de_nueva_factura_con_productos_del_catalogo(): void
    {
        $this->as(fn () => \App\Modules\Products\Models\Product::create(['property_id' => $this->a['property']->id, 'name' => 'Cerveza', 'category' => 'restauracion', 'price' => 3.5]));

        $this->actingAs($this->a['user'])->get($this->url('/invoices/new'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('InvoiceNew')
                ->where('properties.0.id', $this->a['property']->id)
                ->where('properties.0.products.0.name', 'Cerveza')
                ->where('properties.0.cash_open', false)
                ->where('categories.restauracion.vat', 10)
                ->where('limit', 3000));
    }

    public function test_venta_sin_reserva_con_iva_por_categoria_y_registro_verifactu(): void
    {
        $this->sale()->assertRedirect();

        $this->as(function () {
            $inv = Invoice::with('lines')->latest('created_at')->first();
            $this->assertNull($inv->reservation_id);
            $this->assertSame('F2', $inv->type);
            $this->assertSame('15.70', $inv->total);
            // 3,60 € al 10 % -> 3,27 + 0,33 ; 12,10 € al 21 % -> 10,00 + 2,10
            $this->assertSame([['rate' => '10.00', 'base' => '3.27', 'vat' => '0.33'], ['rate' => '21.00', 'base' => '10.00', 'vat' => '2.10']], $inv->vatBreakdown());
            $this->assertStringStartsWith('Venta en ', $inv->description);
            $this->assertSame('accepted', $inv->altaRecord->status); // envío simulado
            $this->assertSame([], Envelope::validate(Envelope::body($inv->legalEntity, VerifactuRecord::with('invoice')->orderBy('sequence')->get())));
        });
    }

    public function test_venta_completa_y_limites(): void
    {
        // Completa sin NIF: no.
        $this->sale(['type' => 'F1'])->assertSessionHasErrors('customer_tax_id');
        // Simplificada por encima de 3.000 €: no.
        $this->sale(['lines' => [['description' => 'Evento', 'quantity' => 1, 'unit_price' => 3500, 'category' => 'otros']]])->assertSessionHas('error');
        // Completa con datos del cliente.
        $this->sale(['type' => 'F1', 'customer_name' => 'Empresa SL', 'customer_tax_id' => 'b12345678'])->assertRedirect();
        $this->as(fn () => $this->assertSame(['F1', 'B12345678'], [Invoice::first()->type, Invoice::first()->customer_tax_id]));
        // Un alojamiento ajeno no existe.
        $this->sale(['property_id' => '01a00000-0000-7000-8000-000000000000'])->assertNotFound();
    }

    public function test_cobro_en_efectivo_se_apunta_en_la_caja_abierta(): void
    {
        // Sin caja abierta, no se puede apuntar.
        $this->sale(['cash' => true])->assertSessionHas('error');
        $this->as(fn () => $this->assertSame(0, Invoice::count()));

        $this->actingAs($this->a['user'])->post($this->url('/cash/open'), ['property_id' => $this->a['property']->id, 'opening_float' => 100]);
        $this->sale(['cash' => true])->assertRedirect();
        $this->as(function () {
            $m = CashMovement::first();
            $this->assertSame('15.70', (string) $m->amount);
            $this->assertSame('Factura '.Invoice::first()->number, $m->concept);
        });
    }

    public function test_rectificativa_parcial_y_despues_total_por_lo_que_queda(): void
    {
        $r = $this->a['reservation']; // 300 € de estancia
        $this->as(fn () => app(Folio::class)->addCharge($r, ['category' => 'minibar', 'concept' => 'Minibar', 'quantity' => 1, 'unit_price' => 22], null));
        $orig = $this->as(fn () => app(Invoicing::class)->issueForReservation($r, 'F2', [], null));
        [$stay, $minibar] = $this->as(fn () => $orig->lines()->orderBy('position')->get()->all());

        // Se devuelven 10 € del minibar (mal cobrado).
        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$orig->id}/rectify"), ['reason' => 'Minibar mal cobrado', 'lines' => [$minibar->id => '10.00']])
            ->assertRedirect()->assertSessionHas('success');

        $this->as(function () use ($orig, $r, $minibar) {
            $rect = Invoice::with('lines')->where('rectified_invoice_id', $orig->id)->first();
            $this->assertSame(['R5', '-10.00'], [$rect->type, $rect->total]);
            $this->assertSame($minibar->id, $rect->lines[0]->rectifies_line_id);
            $this->assertSame(['-9.09', '-0.91'], [(string) $rect->lines[0]->base, (string) $rect->lines[0]->vat]);
            $this->assertStringContainsString('Devolución parcial: Minibar', $rect->lines[0]->description);
            $this->assertSame('issued', $orig->fresh()->status); // sigue vigente por el resto
            $this->assertSame($orig->id, $r->fresh()->invoice_id); // y la reserva sigue facturada
            $this->assertStringContainsString('<sum1:TipoRectificativa>I</sum1:TipoRectificativa>', $rect->altaRecord->xml);
            $this->assertSame(['12.00', '300.00'], [app(Invoicing::class)->remainingLines($orig->fresh('lines'))[$minibar->id]['amount'], app(Invoicing::class)->remainingLines($orig->fresh('lines'))[$orig->lines()->orderBy('position')->first()->id]['amount']]);
        });

        // No se puede devolver más de lo que queda.
        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$orig->id}/rectify"), ['reason' => 'Otra vez el minibar', 'lines' => [$minibar->id => '12.01']])
            ->assertSessionHas('error');

        // La vista muestra lo que queda de cada línea y las rectificativas.
        $this->actingAs($this->a['user'])->get($this->url("/invoices/{$orig->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('invoice.lines.1.remaining', '12.00')->has('invoice.rectifications', 1));

        // La total abona solo lo que queda, con base y cuota exactas, y libera la reserva.
        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$orig->id}/rectify"), ['reason' => 'El cliente pide factura completa'])->assertRedirect();
        $this->as(function () use ($orig, $r, $stay) {
            $total = Invoice::with('lines')->where('rectified_invoice_id', $orig->id)->orderByDesc('number')->first();
            $this->assertSame('-312.00', $total->total);
            $this->assertSame('0.00', bcadd(bcadd((string) $orig->base_total, (string) Invoice::where('rectified_invoice_id', $orig->id)->sum('base_total'), 2), '0', 2));
            $this->assertSame('0.00', bcadd((string) $orig->vat_total, (string) Invoice::where('rectified_invoice_id', $orig->id)->sum('vat_total'), 2));
            $this->assertSame($stay->description, $total->lines[0]->description); // línea entera: mismo concepto
            $this->assertSame('rectified', $orig->fresh()->status);
            $this->assertNull($r->fresh()->invoice_id);
            $this->assertSame([], app(Chain::class)->verify($orig->legalEntity));
        });

        // Ya rectificada del todo: no admite más.
        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$orig->id}/rectify"), ['reason' => 'Una tercera vez', 'lines' => [$minibar->id => '1']])->assertSessionHas('error');
    }

    public function test_rectificativa_parcial_que_completa_el_total_cierra_la_original(): void
    {
        $this->sale()->assertRedirect();
        $orig = $this->as(fn () => Invoice::with('lines')->first());
        $lines = $orig->lines->mapWithKeys(fn ($l) => [$l->id => (string) $l->amount])->all();

        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$orig->id}/rectify"), ['reason' => 'Devolución de todo', 'lines' => $lines])->assertRedirect();
        $this->as(fn () => $this->assertSame(['rectified', '-15.70'], [$orig->fresh()->status, Invoice::where('rectified_invoice_id', $orig->id)->value('total')]));

        // Sin importes elegidos no hay rectificativa.
        $this->sale()->assertRedirect();
        $other = $this->as(fn () => Invoice::where('status', 'issued')->where('type', 'F2')->latest('created_at')->first());
        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$other->id}/rectify"), ['reason' => 'Nada que devolver', 'lines' => ['x' => '0']])->assertSessionHas('error');
    }
}
