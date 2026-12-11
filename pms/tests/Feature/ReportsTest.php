<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Reports\Reports;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Informes: ocupación, ADR y RevPAR, producción por canal, caja y facturación. */
class ReportsTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        // Doble (100 €), A1 y A2. Reserva directa en A1 del lunes 1 al jueves 4 de marzo: 3 × 100 €.
        $this->a = $this->makeTenantWithData('a');
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function ids(): array
    {
        return [$this->a['property']->id];
    }

    /** Booking en A2 del 2 al 5 de marzo por 330 € (sin precio por noche: 110 €/noche) y una cancelada. */
    private function booking(): Reservation
    {
        return $this->in(function () {
            app(CreateReservation::class)->handle(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-10', 'departure' => '2027-03-12', 'holder_name' => 'Cancelada', 'channel' => 'airbnb', 'total' => '200'])
                ->forceFill(['status' => Reservation::CANCELLED])->save();

            return app(CreateReservation::class)->handle(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-02', 'departure' => '2027-03-05', 'holder_name' => 'Emma', 'channel' => 'booking', 'total' => '330']);
        });
    }

    public function test_ocupacion_adr_y_revpar_por_dia_y_por_mes(): void
    {
        $this->booking();
        $d = $this->in(fn () => app(Reports::class)->occupancy($this->ids(), '2027-03-01', '2027-03-03'));

        $this->assertSame('day', $d['group']);
        $this->assertSame(['2027-03-01', 2, 1, 50.0, '100.00'], [$d['rows'][0]['period'], $d['rows'][0]['available'], $d['rows'][0]['sold'], $d['rows'][0]['occupancy'], $d['rows'][0]['revenue']]);
        $this->assertSame([2, 100.0, '210.00', '105.00', '105.00'], [$d['rows'][1]['sold'], $d['rows'][1]['occupancy'], $d['rows'][1]['revenue'], $d['rows'][1]['adr'], $d['rows'][1]['revpar']]);
        // 6 disponibles, 5 vendidas (3 directas + 2 de Booking dentro del rango), 300 + 220 €.
        $this->assertSame([6, 5, 83.3, '520.00', '104.00', '86.67'], array_values(array_diff_key($d['totals'], ['period' => 1])));

        $y = $this->in(fn () => app(Reports::class)->occupancy($this->ids(), '2027-01-01', '2027-12-31'));
        $this->assertSame('month', $y['group']);
        $this->assertCount(12, $y['rows']);
        $this->assertSame(['2027-03', 62, 6, '630.00'], [$y['rows'][2]['period'], $y['rows'][2]['available'], $y['rows'][2]['sold'], $y['rows'][2]['revenue']]);
        $this->assertSame(730, $y['totals']['available']);
    }

    public function test_produccion_por_canal(): void
    {
        $this->booking();
        $d = $this->in(fn () => app(Reports::class)->channels($this->ids(), '2027-03-01', '2027-03-31'));

        $this->assertSame(['booking', 1, 3, '330.00', '110.00', 52.4, 0], array_values($d['rows'][0])); // más ingresos, primero
        $this->assertSame(['direct', 1, 3, '300.00', '100.00', 47.6, 0], array_values($d['rows'][1]));
        $this->assertSame(['airbnb', 0, 0, '0.00', '0.00', 0.0, 1], array_values($d['rows'][2])); // solo la cancelación
        $this->assertSame(['reservations' => 2, 'nights' => 6, 'revenue' => '630.00', 'adr' => '105.00', 'cancelled' => 1], $d['totals']);
    }

    public function test_caja_por_forma_de_pago_y_dia_con_devoluciones(): void
    {
        $r = $this->a['reservation'];
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/payment"), ['amount' => '100', 'method' => 'card'])->assertSessionHas('success');
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/payment"), ['amount' => '50'])->assertSessionHas('success'); // efectivo por defecto
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/payment"), ['amount' => '5', 'method' => 'online'])->assertSessionHasErrors('method'); // no se elige a mano
        $this->in(fn () => app(FrontDesk::class)->pay($r->fresh(), '-20.00', 'card', null, 'Devolución'));
        $this->travelTo('2027-02-21 09:00:00');
        $this->in(fn () => app(FrontDesk::class)->pay($r->fresh(), '30.00', 'transfer'));

        $this->assertSame('160.00', $this->in(fn () => (string) $r->fresh()->paid));
        $this->in(fn () => $this->assertSame(4, Payment::count()));

        $day = $this->in(fn () => app(Reports::class)->cash($this->ids(), '2027-02-20', '2027-02-20'));
        $this->assertSame('130.00', $day['total']);
        $this->assertSame(['card' => '80.00', 'cash' => '50.00'], $day['by_method']);
        $this->assertSame('Recepción', $day['movements'][0]['user']);

        $both = $this->in(fn () => app(Reports::class)->cash($this->ids(), '2027-02-20', '2027-02-21'));
        $this->assertSame('160.00', $both['total']);
        $this->assertCount(2, $both['by_day']);
    }

    public function test_facturacion_con_desglose_de_iva_y_anuladas_que_no_suman(): void
    {
        $inv = app(Invoicing::class);
        $first = $this->in(fn () => $inv->issueForReservation($this->a['reservation'], 'F1', ['name' => 'Empresa SL', 'tax_id' => 'B12345678'], null));
        $second = $this->in(fn () => $inv->issueForReservation($this->booking(), 'F2', [], null));
        $this->in(fn () => $inv->void($second->fresh(), 'Error'));

        $d = $this->in(fn () => app(Reports::class)->invoices($this->ids(), '2027-02-01', '2027-02-28'));
        $this->assertCount(2, $d['rows']);
        $this->assertSame(['10'], $d['rates']);
        $this->assertSame([$first->number, 'Empresa SL', 'B12345678', 'issued'], [$d['rows'][0]['number'], $d['rows'][0]['customer'], $d['rows'][0]['customer_tax_id'], $d['rows'][0]['status']]);
        $this->assertSame(['base' => '272.73', 'vat' => '27.27'], $d['rows'][0]['by_rate']['10']);
        $this->assertSame('voided', $d['rows'][1]['status']);
        $this->assertSame(['272.73', '27.27', '300.00'], [$d['totals']['base'], $d['totals']['vat'], $d['totals']['total']]);
    }

    public function test_pagina_csv_y_permisos(): void
    {
        $this->booking();
        $this->actingAs($this->a['user'])->get($this->url('/reports?report=channels&from=2027-03-01&to=2027-03-31'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports')->where('report', 'channels')->where('data.totals.revenue', '630.00'));
        // Sin fechas: el mes en curso.
        $this->actingAs($this->a['user'])->get($this->url('/reports'))->assertInertia(fn ($p) => $p->where('from', '2027-02-01')->where('to', '2027-02-28'));

        $csv = $this->actingAs($this->a['user'])->get($this->url('/reports/occupancy.csv?from=2027-03-01&to=2027-03-03'))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = explode("\n", trim(substr($csv, 3)));
        $this->assertSame('Periodo;"Noches disponibles";"Noches vendidas";"Ocupación %";"Ingresos alojamiento";ADR;RevPAR', $lines[0]);
        $this->assertSame('2027-03-02;2;2;100;210,00;105,00;105,00', $lines[2]);
        $this->assertSame('Total;6;5;83,3;520,00;104,00;86,67', $lines[4]);

        // Recepción no ve informes; gerente sí.
        [$recepcion, $gerente] = $this->in(fn () => [
            User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => true]),
            User::create(['name' => 'G', 'email' => 'g@a.test', 'password' => 'x', 'role' => 'gerente', 'all_properties' => true]),
        ]);
        $this->actingAs($recepcion)->get($this->url('/reports'))->assertForbidden();
        $this->actingAs($recepcion)->get($this->url('/reports/cash.csv'))->assertForbidden();
        $this->actingAs($gerente)->get($this->url('/reports?report=invoicing'))->assertOk()->assertInertia(fn ($p) => $p->where('from', '2027-01-01')->where('to', '2027-01-31'));
    }
}
