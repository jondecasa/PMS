<?php

namespace Tests\Feature;

use App\Modules\Products\Models\Product;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Reports\BoardReport;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Informes → Régimen: desayunos, comidas y cenas por día, con adultos y niños. */
class BoardReportTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-01 10:00:00');
        $this->a = $this->makeTenantWithData('a'); // A1 y A2, dobles; reserva en A1 del 1 al 4 de marzo
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function plan(string $name, string $board): RatePlan
    {
        return $this->in(fn () => RatePlan::create([
            'property_id' => $this->a['property']->id, 'name' => $name, 'board' => $board, 'refundable' => true, 'percent' => 0,
            'per_guest' => 0, 'is_default' => false, 'active' => true, 'online' => false, 'sort' => 5,
        ]));
    }

    private function book(array $data): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle($data + [
            'unit_id' => $this->a['units'][0]->id, 'holder_name' => 'Lucía Martín', 'adults' => 2,
        ]));
    }

    private function product(string $name, string $meal, string $pricing): Product
    {
        return $this->in(fn () => Product::create(['property_id' => $this->a['property']->id, 'name' => $name, 'category' => 'restauracion', 'price' => 10, 'pricing' => $pricing, 'meal' => $meal]));
    }

    private function charge(Reservation $r, Product $p, float $q, string $date): void
    {
        $this->in(fn () => $r->charges()->create([
            'product_id' => $p->id, 'category' => 'restauracion', 'concept' => $p->name, 'quantity' => $q, 'unit_price' => 10,
            'amount' => 10 * $q, 'vat_rate' => 10, 'service_date' => $date,
        ]));
    }

    private function report(string $from, string $to): array
    {
        return $this->in(fn () => app(BoardReport::class)->run([$this->a['property']->id], $from, $to));
    }

    private function day(array $report, string $date): array
    {
        return collect($report['rows'])->firstWhere('date', $date);
    }

    public function test_regimen_del_plan_y_extras_por_dia(): void
    {
        $half = $this->plan('Media pensión', 'half');
        $bb = $this->plan('Con desayuno', 'breakfast');
        // Media pensión, 1 adulto y 1 niño, del 4 al 7: cena el 4, 5 y 6; desayuno el 5, 6 y 7.
        $this->book(['arrival' => '2027-02-04', 'departure' => '2027-02-07', 'adults' => 1, 'children' => 1, 'rate_plan_id' => $half->id]);
        // Solo alojamiento en A2 del 5 al 7, con desayuno comprado para 2 por persona y noche y 3 cenas sueltas el 5.
        $r = $this->book(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-05', 'departure' => '2027-02-07', 'holder_name' => 'John Miller']);
        $breakfast = $this->product('Desayuno', 'breakfast', 'person_night');
        $this->charge($r, $breakfast, 4, '2027-02-05');
        $this->charge($r, $this->product('Cena', 'dinner', 'unit'), 3, '2027-02-05');
        // Un cargo anulado no cuenta.
        $this->charge($r, $this->product('Comida', 'lunch', 'unit'), 2, '2027-02-06');
        $this->in(fn () => $r->charges()->where('concept', 'Comida')->update(['voided_at' => now()]));
        // Con desayuno incluido y además un desayuno comprado: no se cuenta dos veces. Cancelada: nada.
        $c = $this->book(['arrival' => '2027-02-10', 'departure' => '2027-02-11', 'rate_plan_id' => $bb->id]);
        $this->charge($c, $breakfast, 2, '2027-02-10');
        $x = $this->book(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-10', 'departure' => '2027-02-12', 'rate_plan_id' => $half->id]);
        $this->in(fn () => $x->forceFill(['status' => Reservation::CANCELLED])->save());

        $d = $this->report('2027-02-04', '2027-02-11');
        $this->assertSame(['guests' => [1, 1], 'breakfast' => [0, 0], 'lunch' => [0, 0], 'dinner' => [1, 1]], array_diff_key($this->day($d, '2027-02-04'), ['date' => 1]));
        $this->assertSame(['guests' => [3, 1], 'breakfast' => [1, 1], 'lunch' => [0, 0], 'dinner' => [4, 1]], array_diff_key($this->day($d, '2027-02-05'), ['date' => 1]));
        $this->assertSame(['guests' => [3, 1], 'breakfast' => [3, 1], 'lunch' => [0, 0], 'dinner' => [1, 1]], array_diff_key($this->day($d, '2027-02-06'), ['date' => 1]));
        $this->assertSame(['guests' => [0, 0], 'breakfast' => [3, 1], 'lunch' => [0, 0], 'dinner' => [0, 0]], array_diff_key($this->day($d, '2027-02-07'), ['date' => 1]));
        $this->assertSame([2, 0], $this->day($d, '2027-02-11')['breakfast']);
        $this->assertSame([9, 3], $d['totals']['breakfast']);
        $this->assertSame([6, 3], $d['totals']['dinner']);
        $this->assertSame([0, 0], $d['totals']['lunch']);

        $items = collect($d['detail']['2027-02-06']);
        $this->assertSame(['Lucía Martín', 'John Miller'], $items->pluck('holder')->all());
        $this->assertSame(['breakfast' => [1, 1], 'dinner' => [1, 1]], $items[0]['meals']);
        $this->assertSame(['breakfast' => [2, 0]], $items[1]['meals']);

        // Pensión completa: también la comida.
        $this->in(fn () => $half->update(['board' => 'full']));
        $this->assertSame([1, 1], $this->day($this->report('2027-02-06', '2027-02-06'), '2027-02-06')['lunch']);
        // Periodos largos: sin detalle.
        $this->assertNull($this->report('2027-01-01', '2027-04-30')['detail']);
    }

    public function test_pantalla_csv_y_producto_marcado_como_comida(): void
    {
        $this->book(['arrival' => '2027-02-04', 'departure' => '2027-02-06', 'rate_plan_id' => $this->plan('Con desayuno', 'breakfast')->id]);
        $url = fn (string $p) => "http://a.pms.test{$p}";
        $this->actingAs($this->a['user']);

        $this->get($url('/informes?report=regimen&from=2027-02-04&to=2027-02-06'))->assertInertia(fn (Assert $p) => $p
            ->where('report', 'regimen')->where('data.totals.breakfast', [4, 0])->has('data.detail.2027-02-05', 1));
        // Por defecto, las dos próximas semanas.
        $this->get($url('/informes?report=regimen'))->assertInertia(fn (Assert $p) => $p->where('from', '2027-02-01')->where('to', '2027-02-14'));

        $csv = $this->get($url('/informes/regimen.csv?from=2027-02-04&to=2027-02-06'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Desayunos adultos', $csv);
        $this->assertStringContainsString('05/02/2027;2;0;2;0;0;0;0;0', $csv);
        $this->assertStringContainsString('Total;4;0;4;0;0;0;0;0', $csv);

        $this->post($url("/configuracion/productos/{$this->a['property']->id}"), ['name' => 'Cena menú', 'category' => 'restauracion', 'price' => '18,00', 'pricing' => 'unit', 'active' => true, 'online' => false, 'meal' => 'dinner'])
            ->assertSessionHasNoErrors();
        $this->post($url("/configuracion/productos/{$this->a['property']->id}"), ['name' => 'X', 'category' => 'restauracion', 'price' => '1', 'pricing' => 'unit', 'active' => true, 'online' => false, 'meal' => 'merienda'])
            ->assertSessionHasErrors('meal');
        $this->in(fn () => $this->assertSame('dinner', Product::where('name', 'Cena menú')->value('meal')));
    }
}
