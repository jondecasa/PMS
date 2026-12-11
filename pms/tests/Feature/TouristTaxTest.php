<?php

namespace Tests\Feature;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\TouristTax\TouristTax;
use Tests\TestCase;

/** Tasa turística: reglas por comunidad, cargo en la ficha, factura no sujeta a IVA y liquidación. */
class TouristTaxTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 12:00:00');
        $this->a = $this->makeTenantWithData('a');
        $this->actingAs($this->a['user']);
        // Familias de hasta 4.
        $this->in(fn () => $this->a['units'][1]->unitType->forceFill(['capacity' => 4])->save());
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function configure(array $tax): void
    {
        $this->put($this->url('/settings/tourist-tax/'.$this->a['property']->id), $tax + [
            'enabled' => true, 'region' => 'cataluna', 'rate' => '1.50', 'max_nights' => 7, 'exempt_under' => 17,
            'long_from' => null, 'long_percent' => 0, 'low_months' => [], 'low_percent' => 0, 'concept' => 'Impuesto sobre estancias turísticas',
        ])->assertSessionHas('success');
    }

    private function stay(int $nights, int $adults = 2, int $children = 0, string $arrival = '2027-03-01'): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => $arrival,
            'departure' => \Carbon\CarbonImmutable::parse($arrival)->addDays($nights)->toDateString(),
            'holder_name' => 'Ana Pérez', 'adults' => $adults, 'children' => $children,
        ]));
    }

    private function guest(string $name, string $birth): array
    {
        return [
            'first_name' => $name, 'last_name' => 'Pérez', 'document_type' => 'PASAPORTE', 'document_number' => '19AB12345',
            'nationality' => 'FR', 'birth_date' => $birth, 'sex' => 'F',
            'address' => '3 rue de Rivoli', 'postal_code' => '75001', 'country' => 'FR', 'municipality_name' => 'Paris', 'phone' => '+33600000000',
        ];
    }

    private function taxCharge(Reservation $r): ?Charge
    {
        return $this->in(fn () => Charge::where('reservation_id', $r->id)->where('category', TouristTax::CATEGORY)->whereNull('voided_at')->first());
    }

    public function test_sin_configurar_no_hay_tasa(): void
    {
        $r = $this->stay(3);
        $this->post($this->url("/reservations/{$r->id}/tourist-tax"))->assertSessionHas('success');
        $this->assertNull($this->taxCharge($r));
        $this->getJson($this->url("/reservations/{$r->id}"))->assertJsonPath('tourist_tax', null);
    }

    public function test_cataluna_tope_de_noches_y_menores_exentos_por_su_edad(): void
    {
        $this->configure([]);
        // 9 noches, pero solo pagan 7. Dos adultos y una niña de 10 años (exenta: menor de 17).
        $r = $this->stay(9, 2, 1);
        $this->getJson($this->url("/reservations/{$r->id}"))->assertJsonPath('tourist_tax.amount', '21.00')->assertJsonPath('tourist_tax.charged', false);

        $this->post($this->url("/reservations/{$r->id}/checkin"), [
            'guests' => [$this->guest('Ana', '1980-05-02'), $this->guest('Luis', '1979-01-10'), $this->guest('Eva', '2016-07-01') + ['kinship' => 'HJ']],
            'signed' => true, 'payment' => 'card',
        ])->assertSessionHas('checked_in');

        $c = $this->taxCharge($r);
        $this->assertSame(['21.00', '0.00'], [(string) $c->amount, (string) $c->vat_rate]); // 2 × 7 × 1,50
        $this->assertSame(['persons' => 2, 'exempt' => 1, 'taxable_nights' => 7, 'stays' => 14, 'source' => 'guests'], array_intersect_key($c->tax_detail, array_flip(['persons', 'exempt', 'taxable_nights', 'stays', 'source'])));
        $this->assertStringContainsString('2 personas × 7 noches', $c->concept);

        // Recalcular sin cambios no duplica.
        $this->post($this->url("/reservations/{$r->id}/tourist-tax"));
        $this->assertSame(1, $this->in(fn () => Charge::where('category', TouristTax::CATEGORY)->count()));

        // La salida exige cobrarla: el alojamiento ya está pagado, falta la tasa.
        $this->post($this->url("/reservations/{$r->id}/checkout"))->assertSessionHas('error');
    }

    public function test_baleares_reduccion_por_estancia_larga_y_temporada_baja(): void
    {
        $this->configure(['region' => 'baleares', 'rate' => '4.00', 'max_nights' => null, 'exempt_under' => 16, 'long_from' => 9, 'long_percent' => 50, 'low_months' => [11, 12, 1, 2, 3, 4], 'low_percent' => 75]);
        // 10 noches desde el 25 de abril: 25–30 abril (6 noches de temporada baja) y 1–4 mayo (4 noches).
        // Noches 1–6: 4 × 25 % = 1; 7–8: 4; 9–10: 4 × 50 % = 2. Por persona: 6 + 8 + 4 = 18. Dos adultos: 36.
        $r = $this->stay(10, 2, 0, '2027-04-25');
        $this->post($this->url("/reservations/{$r->id}/tourist-tax"));
        $this->assertSame('36.00', (string) $this->taxCharge($r)->amount);
        $this->assertSame('booking', $this->taxCharge($r)->tax_detail['source']);
    }

    public function test_la_factura_lleva_la_tasa_no_sujeta_a_iva(): void
    {
        $this->configure([]);
        $r = $this->stay(3); // 3 noches, 2 adultos: 9 €
        $this->post($this->url("/reservations/{$r->id}/invoice"), ['type' => 'F2'])->assertSessionHas('success');

        $inv = $this->in(fn () => Invoice::with('lines')->firstOrFail());
        $line = $inv->lines->firstWhere('not_subject', true);
        $this->assertSame(['9.00', '0.00'], [(string) $line->amount, (string) $line->vat]);
        $stay = (string) $this->in(fn () => Reservation::find($r->id)->total);
        $this->assertSame(bcadd($stay, '9.00', 2), (string) $inv->total);
        $this->assertSame('9.00', $inv->notSubjectTotal());
        $this->assertSame(bcsub(bcsub((string) $inv->total, (string) $inv->vat_total, 2), '9.00', 2), (string) $inv->base_total); // la base no incluye la tasa
        $this->assertCount(1, $inv->vatBreakdown());

        // Verifactu: un desglose N1 con el importe no sujeto.
        $xml = $this->in(fn () => $inv->altaRecord()->first()->xml ?? '');
        if ($xml !== '') {
            $this->assertStringContainsString('CalificacionOperacion>N1</', $xml);
            $this->assertStringContainsString('BaseImponibleOimporteNoSujeto>9.00</', $xml);
        }

        // Facturada, queda fija aunque cambien las reglas.
        $this->configure(['rate' => '5.00']);
        $this->post($this->url("/reservations/{$r->id}/tourist-tax"));
        $this->assertSame('9.00', (string) $this->taxCharge($r)->amount);
    }

    public function test_cancelar_quita_la_tasa_y_la_liquidacion_la_suma(): void
    {
        $this->configure([]);
        $keep = $this->stay(2);           // 2 × 2 × 1,50 = 6
        $cancel = $this->stay(4, 1, 0, '2027-03-10');
        $this->post($this->url("/reservations/{$keep->id}/tourist-tax"));
        $this->post($this->url("/reservations/{$cancel->id}/tourist-tax"));
        $this->assertNotNull($this->taxCharge($cancel));
        $this->post($this->url("/reservations/{$cancel->id}/cancel"))->assertSessionHas('success');
        $this->assertNull($this->taxCharge($cancel));

        $this->get($this->url('/reports?report=tourist-tax&from=2027-03-01&to=2027-03-31'))->assertInertia(fn ($p) => $p
            ->where('data.totals.amount', '6.00')->where('data.totals.stays', 4)->has('data.rows', 1));
        $csv = $this->get($this->url('/reports/tourist-tax.csv?from=2027-03-01&to=2027-03-31'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Estancias', $csv);
        $this->assertStringContainsString('6,00', $csv);
    }

    public function test_otro_inquilino_no_toca_la_configuracion(): void
    {
        $b = $this->makeTenantWithData('b');
        $this->actingAs($b['user'])->put('http://b.pms.test/settings/tourist-tax/'.$this->a['property']->id, ['enabled' => true, 'region' => 'otra', 'rate' => 1, 'exempt_under' => 0, 'long_percent' => 0, 'low_percent' => 0, 'concept' => 'X'])->assertNotFound();
        $this->assertNull($this->in(fn () => Property::find($this->a['property']->id)->tourist_tax));
    }
}
