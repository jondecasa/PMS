<?php

namespace Tests\Feature;

use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Rates\RateEngine;
use App\Modules\Reservations\Actions\MoveReservation;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Tarifas: temporadas, fin de semana, personas extra, planes y restricciones. */
class RatesTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // tipología Doble (2 pax, 100 €), unidades A1 y A2
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    /** Presupuesto en A2 (libre). Del jueves 4 al domingo 7 de marzo de 2027: jueves, viernes y sábado. */
    private function quote(string $arrival = '2027-03-04', string $departure = '2027-03-07', int $adults = 2, int $children = 0, ?RatePlan $plan = null): array
    {
        return $this->in(fn () => app(RateEngine::class)->quote($this->a['units'][1]->fresh(), $arrival, $departure, $adults, $children, $plan));
    }

    private function season(array $attrs): RateSeason
    {
        return $this->in(fn () => RateSeason::create(['property_id' => $this->a['property']->id, 'name' => 'Temporada', ...$attrs]));
    }

    private function plan(array $attrs): RatePlan
    {
        return $this->in(fn () => RatePlan::create(['property_id' => $this->a['property']->id, 'name' => 'Plan', ...$attrs]));
    }

    public function test_sin_configurar_cobra_el_precio_base_con_el_recargo_de_fin_de_semana(): void
    {
        $q = $this->quote();
        $this->assertSame('340.00', $q['total']); // 100 + 120 + 120
        $this->assertSame(['100.00', '120.00', '120.00'], array_column($q['nights'], 'price'));

        $this->in(fn () => $this->a['property']->forceFill(['weekend_percent' => 0])->save());
        $this->assertSame('300.00', $this->quote()['total']);
    }

    public function test_temporadas_pintadas_con_su_precio_y_una_por_dia(): void
    {
        $type = $this->a['units'][1]->unit_type_id;
        $this->paintSeason($this->a['tenant'], $this->a['property']->id, 'Primavera', '2027-03-01', '2027-05-31', [$type => 110]);
        $this->assertSame('374.00', $this->quote()['total']); // 110 + 132 + 132 (fin de semana +20 %)

        // Pintar encima sustituye la temporada de esos días.
        $this->paintSeason($this->a['tenant'], $this->a['property']->id, 'Puente', '2027-03-05', '2027-03-06', [$type => 150]);
        $q = $this->quote();
        $this->assertSame(['110.00', '180.00', '180.00'], array_column($q['nights'], 'price'));
        $this->assertSame(['Primavera', 'Puente', 'Puente'], array_column($q['nights'], 'season'));
        $this->assertSame(['season', 'season', 'season'], array_column($q['nights'], 'source'));

        // Una temporada sin precio para la tipología cobra el precio base.
        $this->paintSeason($this->a['tenant'], $this->a['property']->id, 'Sin precio', '2027-03-04', '2027-03-04', []);
        $q = $this->quote();
        $this->assertSame(['100.00', 'base', 'Sin precio'], [$q['nights'][0]['price'], $q['nights'][0]['source'], $q['nights'][0]['season']]);
    }

    public function test_personas_de_mas_pagan_su_suplemento(): void
    {
        $this->in(fn () => $this->a['units'][1]->unitType->update(['capacity' => 4, 'included_guests' => 2, 'extra_adult' => 20, 'extra_child' => 10]));

        $this->assertSame('340.00', $this->quote(adults: 2)['total']);
        $this->assertSame('430.00', $this->quote(adults: 3, children: 1)['total']); // +30 por noche
        $this->assertSame('370.00', $this->quote(adults: 1, children: 2)['total']); // 1 niño cabe en las incluidas: +10
    }

    public function test_planes_ajustan_el_precio_y_se_guardan_en_la_reserva(): void
    {
        $standard = $this->plan(['name' => 'Estándar', 'is_default' => true]);
        $nonRef = $this->plan(['name' => 'No reembolsable', 'percent' => -10, 'refundable' => false]);
        $breakfast = $this->plan(['name' => 'Con desayuno', 'board' => 'breakfast', 'per_guest' => 12]);

        $this->assertSame('306.00', $this->quote(plan: $nonRef)['total']);    // 340 − 10 %
        $this->assertSame('412.00', $this->quote(plan: $breakfast)['total']); // 340 + 2 × 12 × 3

        $this->actingAs($this->a['user'])->getJson($this->url('/presupuesto?unit_id='.$this->a['units'][1]->id.'&arrival=2027-03-04&departure=2027-03-07&adults=2'))
            ->assertOk()
            ->assertJsonPath('plans.0.name', 'Estándar')
            ->assertJsonPath('plans.0.total', '340.00')
            ->assertJsonCount(3, 'plans');

        // Sin elegir plan se usa el de por defecto; eligiendo uno, ese.
        $base = ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-04', 'departure' => '2027-03-07', 'holder_name' => 'Ane', 'adults' => 2, 'channel' => 'direct'];
        $this->post($this->url('/reservas'), $base)->assertSessionHasNoErrors();
        $r = $this->in(fn () => Reservation::where('holder_name', 'Ane')->sole());
        $this->assertSame([$standard->id, '340.00'], [$r->rate_plan_id, (string) $r->total]);
        $this->assertCount(3, $r->nightly);

        $this->post($this->url('/reservas'), ['unit_id' => $this->a['units'][0]->id, 'arrival' => '2027-03-10', 'departure' => '2027-03-12', 'holder_name' => 'Mikel', 'adults' => 2, 'channel' => 'direct', 'rate_plan_id' => $nonRef->id])
            ->assertSessionHasNoErrors();
        $m = $this->in(fn () => Reservation::where('holder_name', 'Mikel')->sole());
        $this->assertSame([$nonRef->id, '180.00'], [$m->rate_plan_id, (string) $m->total]); // 2 noches entre semana − 10 %

        // Un plan de otro alojamiento o desactivado, no.
        $this->in(fn () => $nonRef->update(['active' => false]));
        $this->post($this->url('/reservas'), [...$base, 'arrival' => '2027-04-01', 'departure' => '2027-04-02', 'rate_plan_id' => $nonRef->id])
            ->assertSessionHasErrors('rate_plan_id');
    }

    public function test_mover_una_reserva_recalcula_con_su_plan(): void
    {
        $nonRef = $this->plan(['name' => 'No reembolsable', 'percent' => -10, 'is_default' => true]);
        $this->actingAs($this->a['user'])->post($this->url('/reservas'), ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-08', 'departure' => '2027-03-10', 'holder_name' => 'Ane', 'adults' => 2, 'channel' => 'direct']);
        $r = $this->in(fn () => Reservation::where('holder_name', 'Ane')->sole());
        $this->assertSame('180.00', (string) $r->total);

        $moved = $this->in(fn () => app(MoveReservation::class)->handle($r, $this->a['units'][1]->id, '2027-03-12', '2027-03-14')); // viernes y sábado
        $this->assertSame('216.00', (string) $moved->total); // 2 × 120 − 10 %
        $this->assertSame($nonRef->id, $moved->rate_plan_id);
    }

    public function test_restricciones_estancia_minima_y_cierres(): void
    {
        $this->season(['name' => 'Feria', 'starts_on' => '2027-04-10', 'ends_on' => '2027-04-20', 'min_stay' => 3, 'closed_to_departure' => false]);
        $this->season(['name' => 'Cierre', 'starts_on' => '2027-04-25', 'ends_on' => '2027-04-25', 'closed_to_arrival' => true, 'closed_to_departure' => true]);

        $this->assertSame([], $this->quote('2027-04-10', '2027-04-13')['violations']);
        $this->assertCount(1, $this->quote('2027-04-10', '2027-04-12')['violations']);
        $this->assertCount(1, $this->quote('2027-04-25', '2027-04-27')['violations']); // llegada cerrada
        $this->assertCount(1, $this->quote('2027-04-23', '2027-04-25')['violations']); // salida cerrada

        $data = ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-04-10', 'departure' => '2027-04-12', 'holder_name' => 'Ane', 'adults' => 2, 'channel' => 'direct'];
        $this->actingAs($this->a['user'])->post($this->url('/reservas'), $data)
            ->assertSessionHasErrors(['restrictions' => 'Estancia mínima de 3 noches si se llega el 10/04.']);
        $this->assertSame(0, $this->in(fn () => Reservation::where('holder_name', 'Ane')->count()));

        // Recepción puede saltársela.
        $this->post($this->url('/reservas'), $data + ['override_restrictions' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->in(fn () => Reservation::where('holder_name', 'Ane')->count()));
    }

    public function test_configuracion_de_planes_y_temporadas(): void
    {
        $this->actingAs($this->a['user']);
        $pid = $this->a['property']->id;
        $plan = ['property_id' => $pid, 'board' => 'none', 'refundable' => true, 'percent' => 0, 'per_guest' => 0];

        $this->post($this->url('/configuracion/tarifas/planes'), $plan + ['name' => 'Estándar'])->assertSessionHasNoErrors();
        $this->post($this->url('/configuracion/tarifas/planes'), $plan + ['name' => 'Desayuno', 'board' => 'breakfast', 'per_guest' => 12, 'is_default' => true])->assertSessionHasNoErrors();
        $plans = $this->in(fn () => RatePlan::orderBy('name')->get()->keyBy('name'));
        $this->assertTrue($plans['Desayuno']->is_default); // solo uno por defecto
        $this->assertFalse($plans['Estándar']->is_default);
        $this->assertTrue($this->in(fn () => RatePlan::where('name', 'Estándar')->sole()->active));

        // Con reservas no se borra (se desactiva).
        $this->post($this->url('/reservas'), ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-05-03', 'departure' => '2027-05-04', 'holder_name' => 'Ane', 'adults' => 2, 'channel' => 'direct']);
        $this->delete($this->url("/configuracion/tarifas/planes/{$plans['Desayuno']->id}"))->assertSessionHas('error');
        $this->delete($this->url("/configuracion/tarifas/planes/{$plans['Estándar']->id}"))->assertSessionHas('success');

        $season = ['property_id' => $pid, 'name' => 'Verano', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'min_stay' => 2];
        $this->post($this->url('/configuracion/tarifas/temporadas'), $season)->assertSessionHasNoErrors();
        $this->post($this->url('/configuracion/tarifas/temporadas'), ['ends_on' => '2027-06-01'] + $season)->assertSessionHasErrors('ends_on');
        $s = $this->in(fn () => RateSeason::sole());
        $this->assertSame(2, $s->min_stay);

        $this->put($this->url("/configuracion/tarifas/temporadas/{$s->id}"), ['name' => 'Verano', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'closed_to_arrival' => true])->assertSessionHasNoErrors();
        $s = $this->in(fn () => $s->fresh());
        $this->assertSame([null, true], [$s->min_stay, $s->closed_to_arrival]);

        $this->put($this->url("/configuracion/tarifas/alojamiento/{$pid}"), ['weekend_percent' => 15])->assertSessionHasNoErrors();
        $this->get($this->url('/configuracion'))->assertInertia(fn ($p) => $p
            ->where('rates.0.weekend_percent', '15.00')
            ->has('rates.0.seasons', 1)
            ->where('rates.0.plans.0.name', 'Desayuno'));
    }

    public function test_las_reservas_de_canal_conservan_su_importe(): void
    {
        $this->season(['name' => 'Feria', 'starts_on' => '2027-04-10', 'ends_on' => '2027-04-20', 'min_stay' => 5, 'price' => 300]);
        $r = $this->in(fn () => app(\App\Modules\Reservations\Actions\CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-04-10', 'departure' => '2027-04-12',
            'holder_name' => 'Booking', 'channel' => 'booking', 'total' => '250.00',
        ]));
        $this->assertSame('250.00', (string) $r->total);
        $this->assertNull($r->nightly);
    }
}
