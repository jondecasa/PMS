<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\Verifactu\Chain;
use App\Modules\Invoicing\Verifactu\Hasher;
use App\Modules\Invoicing\Verifactu\QrCode;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\Folio;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/** Facturación Verifactu: numeración, desglose, cadena de huellas, rectificación, anulación y aislamiento. */
class InvoicingTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // reserva de 3 noches a 100 € base en la unidad 0
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function reservation(int $unit = 1, string $from = '2027-05-03', int $nights = 2): Reservation
    {
        return $this->as(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][$unit]->id, 'arrival' => $from,
            'departure' => date('Y-m-d', strtotime("{$from} +{$nights} days")), 'holder_name' => 'Lucía Martín',
        ]));
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    public function test_factura_simplificada_con_extras_desglose_y_primer_registro(): void
    {
        $r = $this->a['reservation']; // 2027-03-01 a 03-04 (lunes a jueves): 300 €
        $this->as(fn () => app(Folio::class)->addCharge($r, ['category' => 'parking', 'concept' => 'Parking', 'quantity' => 2, 'unit_price' => 12.10], null));

        $this->actingAs($this->a['user'])
            ->post($this->url("/reservations/{$r->id}/invoice"), ['type' => 'F2'])
            ->assertSessionHas('invoice');

        $this->as(function () use ($r) {
            $inv = Invoice::with('lines', 'records')->first();
            $this->assertSame('S'.now()->year.'-000001', $inv->number);
            $this->assertSame('F2', $inv->type);
            $this->assertSame('324.20', $inv->total);
            // 300 € al 10 % -> 272,73 + 27,27 ; 24,20 € al 21 % -> 20,00 + 4,20
            $this->assertSame('292.73', $inv->base_total);
            $this->assertSame('31.47', $inv->vat_total);
            $this->assertSame([['rate' => '10.00', 'base' => '272.73', 'vat' => '27.27'], ['rate' => '21.00', 'base' => '20.00', 'vat' => '4.20']], $inv->vatBreakdown());
            $this->assertCount(2, $inv->lines);

            $rec = $inv->records->first();
            $this->assertSame(1, $rec->sequence);
            $this->assertNull($rec->previous_hash);
            $this->assertSame(Hasher::hash($rec->hash_input), $rec->hash);
            $this->assertStringContainsString('&Huella=&', $rec->hash_input);
            $this->assertStringContainsString('<sum1:PrimerRegistro>S</sum1:PrimerRegistro>', $rec->xml);
            $this->assertStringContainsString('<sum1:CuotaTotal>31.47</sum1:CuotaTotal>', $rec->xml);
            $this->assertSame('accepted', $rec->status); // envío simulado en cola sync
            $this->assertSame($inv->id, $r->fresh()->invoice_id);
        });
    }

    public function test_los_registros_se_encadenan_y_la_cadena_es_verificable(): void
    {
        $inv = app(Invoicing::class);
        $first = $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));
        $second = $this->as(fn () => $inv->issueForReservation($this->reservation(), 'F1', ['name' => 'Empresa SL', 'tax_id' => 'B12345678'], null));

        $this->as(function () use ($first, $second) {
            $r1 = $first->altaRecord()->first();
            $r2 = $second->altaRecord()->first();
            $this->assertSame(2, $r2->sequence);
            $this->assertSame($r1->hash, $r2->previous_hash);
            $this->assertStringContainsString("&Huella={$r1->hash}&", $r2->hash_input);
            $this->assertStringContainsString('<sum1:RegistroAnterior>', $r2->xml);
            $this->assertStringContainsString('<sum1:NIF>B12345678</sum1:NIF>', $r2->xml);
            $this->assertSame('F'.now()->year.'-000001', $second->number); // serie F independiente de la S
            $this->assertSame([], app(Chain::class)->verify($second->legalEntity));
        });
    }

    public function test_cada_sociedad_tiene_su_propia_cadena_y_numeracion(): void
    {
        $other = $this->as(function () {
            $e = LegalEntity::create(['name' => 'Apartamentos SL', 'tax_id' => 'B87654321']);
            $p = Property::create(['name' => 'Apartamentos', 'legal_entity_id' => $e->id]);
            $t = \App\Modules\Properties\Models\UnitType::create(['name' => 'Apto', 'capacity' => 4, 'base_rate' => 100]);
            $u = $p->units()->create(['unit_type_id' => $t->id, 'name' => 'A1']);

            return app(CreateReservation::class)->handle(['unit_id' => $u->id, 'arrival' => '2027-06-01', 'departure' => '2027-06-02', 'holder_name' => 'X']);
        });
        $inv = app(Invoicing::class);
        $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));
        $b = $this->as(fn () => $inv->issueForReservation($other, 'F2', [], null));

        $this->as(function () use ($b) {
            $this->assertSame('S'.now()->year.'-000001', $b->number);
            $this->assertSame(1, $b->altaRecord()->first()->sequence);
            $this->assertNull($b->altaRecord()->first()->previous_hash);
        });
    }

    public function test_la_ficha_ofrece_facturar_y_despues_muestra_la_factura(): void
    {
        $r = $this->a['reservation'];
        $this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$r->id}"))
            ->assertJsonPath('can_invoice', true)
            ->assertJsonPath('invoice', null);

        $this->post($this->url("/reservations/{$r->id}/invoice"), ['type' => 'F2']);

        $this->getJson($this->url("/reservations/{$r->id}"))
            ->assertJsonPath('can_invoice', false)
            ->assertJsonPath('folio_open', false)
            ->assertJsonPath('invoice.number', 'S'.now()->year.'-000001')
            ->assertJsonCount(1, 'invoices');
    }

    public function test_reglas_de_emision(): void
    {
        $inv = app(Invoicing::class);
        $r = $this->a['reservation'];

        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/invoice"), ['type' => 'F1'])
            ->assertSessionHasErrors(['customer_name', 'customer_tax_id']);

        $this->as(fn () => $inv->issueForReservation($r, 'F2', [], null));
        $this->post($this->url("/reservations/{$r->id}/invoice"), ['type' => 'F2'])->assertSessionHas('error');

        // Más de 3.000 €: no cabe simplificada.
        $big = $this->reservation(1, '2027-07-01', 30);
        $this->post($this->url("/reservations/{$big->id}/invoice"), ['type' => 'F2'])
            ->assertSessionHas('error', 'La factura simplificada no puede superar 3.000 €: emite una factura completa.');
    }

    public function test_facturada_la_reserva_la_ficha_no_admite_cargos(): void
    {
        $r = $this->a['reservation'];
        $this->as(fn () => app(Invoicing::class)->issueForReservation($r, 'F2', [], null));

        $this->actingAs($this->a['user'])
            ->post($this->url("/reservations/{$r->id}/charges"), ['category' => 'otros', 'concept' => 'Tarde', 'quantity' => 1, 'unit_price' => 5])
            ->assertSessionHas('error');
    }

    public function test_rectificativa_total_libera_la_reserva_para_refacturar(): void
    {
        $inv = app(Invoicing::class);
        $r = $this->a['reservation'];
        $orig = $this->as(fn () => $inv->issueForReservation($r, 'F2', [], null));

        $this->actingAs($this->a['user'])
            ->post($this->url("/invoices/{$orig->id}/rectify"), ['reason' => 'El cliente pide factura completa'])
            ->assertRedirect();

        $this->as(function () use ($orig, $r) {
            $rect = Invoice::where('rectified_invoice_id', $orig->id)->first();
            $this->assertSame('R5', $rect->type);
            $this->assertSame('-300.00', $rect->total);
            $this->assertSame('rectified', $orig->fresh()->status);
            $this->assertNull($r->fresh()->invoice_id);
            $this->assertStringContainsString('<sum1:TipoRectificativa>I</sum1:TipoRectificativa>', $rect->altaRecord->xml);
            $this->assertStringContainsString("<sum1:NumSerieFactura>{$orig->number}</sum1:NumSerieFactura>", $rect->altaRecord->xml);
        });

        $this->post($this->url("/reservations/{$r->id}/invoice"), [
            'type' => 'F1', 'customer_name' => 'Lucía Martín', 'customer_tax_id' => '48213765K',
        ])->assertSessionHas('invoice');
        $this->as(fn () => $this->assertSame(3, VerifactuRecord::count()));
    }

    public function test_anulacion_genera_registro_de_anulacion_encadenado(): void
    {
        $inv = app(Invoicing::class);
        $orig = $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));

        $this->actingAs($this->a['user'])->post($this->url("/invoices/{$orig->id}/void"), ['reason' => 'Emitida por error'])->assertSessionHas('success');

        $this->as(function () use ($orig) {
            $rec = VerifactuRecord::where('kind', 'anulacion')->first();
            $this->assertSame(2, $rec->sequence);
            $this->assertStringStartsWith('IDEmisorFacturaAnulada=', $rec->hash_input);
            $this->assertStringContainsString('<sum1:RegistroAnulacion', $rec->xml);
            $this->assertSame('voided', $orig->fresh()->status);
            $this->assertNull($this->a['reservation']->fresh()->invoice_id);
            $this->assertSame([], app(Chain::class)->verify($orig->legalEntity));
        });
        $this->post($this->url("/invoices/{$orig->id}/void"), ['reason' => 'Otra vez'])->assertSessionHas('error');
    }

    public function test_facturas_y_registros_son_inmutables(): void
    {
        $orig = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));

        $this->as(function () use ($orig) {
            $this->assertThrows(fn () => $orig->update(['total' => '1.00']), LogicException::class);
            $this->assertThrows(fn () => $orig->delete(), LogicException::class);
            $this->assertThrows(fn () => $orig->altaRecord->update(['hash' => str_repeat('0', 64)]), LogicException::class);
            $this->assertThrows(fn () => $orig->altaRecord->delete(), LogicException::class);
            $this->assertThrows(fn () => $orig->lines->first()->update(['amount' => '1.00']), LogicException::class);
        });
    }

    public function test_una_manipulacion_directa_en_la_base_de_datos_se_detecta(): void
    {
        $inv = app(Invoicing::class);
        $first = $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->as(fn () => $inv->issueForReservation($this->reservation(), 'F2', [], null));

        $this->as(function () use ($first) {
            DB::table('verifactu_records')->where('sequence', 1)->update(['hash_input' => str_replace('ImporteTotal=300.00', 'ImporteTotal=30.00', $first->altaRecord->hash_input)]);
            $errors = app(Chain::class)->verify($first->legalEntity);
            $this->assertNotEmpty($errors);
            $this->assertStringContainsString('Registro 1', $errors[0]);
        });
    }

    public function test_qr_y_pagina_de_la_factura(): void
    {
        $orig = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));

        $url = $this->as(fn () => QrCode::url($orig->load('legalEntity')));
        $this->assertStringContainsString('nif='.$this->as(fn () => $orig->legalEntity->tax_id), $url);
        $this->assertStringContainsString('numserie=S'.now()->year.'-000001', $url);
        $this->assertStringContainsString('fecha='.now()->format('d-m-Y'), $url);
        $this->assertStringContainsString('importe=300.00', $url);

        $this->actingAs($this->a['user'])->get($this->url("/invoices/{$orig->id}"))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('InvoiceView')->where('invoice.number', $orig->number)->where('qr_url', $url)->has('invoice.breakdown', 1));
    }

    public function test_otro_cliente_ni_un_usuario_sin_el_alojamiento_ven_la_factura(): void
    {
        $orig = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        $b = $this->makeTenantWithData('b');
        $restricted = $this->as(fn () => User::create(['name' => 'Sin acceso', 'email' => 'x@a.test', 'password' => 'secret-pass']));

        $this->actingAs($b['user'])->get("http://b.pms.test/invoices/{$orig->id}")->assertNotFound();
        $this->actingAs($restricted)->get($this->url("/invoices/{$orig->id}"))->assertNotFound();
        $this->actingAs($restricted)->get($this->url('/invoices'))->assertInertia(fn (Assert $p) => $p->has('invoices', 0));
        $this->actingAs($this->a['user'])->get($this->url('/invoices'))
            ->assertInertia(fn (Assert $p) => $p->has('invoices', 1)->where('chains.0.errors', []));
    }

    public function test_el_xml_escapa_caracteres_especiales(): void
    {
        $this->as(fn () => LegalEntity::query()->first()->update(['name' => 'Hoteles Martín & Hijos <SL>']));
        $orig = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));

        $xml = $this->as(fn () => $orig->altaRecord->xml);
        $this->assertStringContainsString('Hoteles Martín &amp; Hijos &lt;SL&gt;', $xml);
        $this->assertNotFalse(simplexml_load_string($xml));
    }
}
