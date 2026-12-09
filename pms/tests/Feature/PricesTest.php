<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Properties\Models\Unit;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\DailyRate;
use App\Modules\Rates\Models\PriceSeason;
use App\Modules\Rates\Models\PriceSeasonDay;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Rates\Models\TariffPrice;
use App\Modules\Rates\Models\UnitCost;
use App\Modules\Rates\RateEngine;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Precios (ARI): temporadas pintadas en el calendario, tarifa base y de cada
 * canal (enlazada con % o con precios propios) y costes por estancia.
 */
class PricesTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // Doble (2 pax, 100 €), A1 y A2
        $this->actingAs($this->a['user']);
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function pid(): string
    {
        return $this->a['property']->id;
    }

    private function typeId(): string
    {
        return $this->a['units'][1]->unit_type_id;
    }

    /** Presupuesto en A2 del jueves 4 al domingo 7 de marzo de 2027 (jueves, viernes y sábado). */
    private function quote(?string $channel = null, int $adults = 2): array
    {
        return $this->in(fn () => app(RateEngine::class)->quote($this->a['units'][1]->fresh(), '2027-03-04', '2027-03-07', $adults, 0, null, $channel));
    }

    private function season(string $name, string $color = '#3b82f6'): PriceSeason
    {
        $this->post($this->url('/configuracion/precios/temporadas'), ['property_id' => $this->pid(), 'name' => $name, 'color' => $color])->assertSessionHasNoErrors();

        return $this->in(fn () => PriceSeason::where('name', $name)->sole());
    }

    private function saveTariff(string $tariff, array $prices, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->put($this->url('/configuracion/precios/tarifas'), ['property_id' => $this->pid(), 'tariff' => $tariff, 'prices' => $prices, ...$extra]);
    }

    public function test_temporadas_se_crean_y_se_pintan_una_por_dia(): void
    {
        $this->get($this->url('/configuracion/precios'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('Prices/Seasons')->has('seasons', 0));

        $alta = $this->season('Alta', '#e5603b');
        $this->post($this->url('/configuracion/precios/temporadas'), ['property_id' => $this->pid(), 'name' => 'Alta', 'color' => '#000000'])->assertSessionHasErrors('name');
        $this->post($this->url('/configuracion/precios/temporadas'), ['property_id' => $this->pid(), 'name' => 'Rara', 'color' => 'rojo'])->assertSessionHasErrors('color');
        $media = $this->season('Media');

        $paint = fn (?string $season, string $from, string $to) => $this->post($this->url('/configuracion/precios/pintar'), ['property_id' => $this->pid(), 'price_season_id' => $season, 'from' => $from, 'to' => $to]);
        $paint($media->id, '2027-03-01', '2027-03-31')->assertSessionHasNoErrors();
        $paint($alta->id, '2027-03-05', '2027-03-06')->assertSessionHasNoErrors(); // encima: sustituye
        $paint(null, '2027-03-31', '2027-03-31')->assertSessionHasNoErrors();     // borrar
        $paint($alta->id, '2027-03-10', '2027-03-01')->assertSessionHasErrors('to');

        $this->in(function () use ($alta, $media) {
            $this->assertSame(30, PriceSeasonDay::count());
            $this->assertSame(2, PriceSeasonDay::where('price_season_id', $alta->id)->count());
            $this->assertSame(28, PriceSeasonDay::where('price_season_id', $media->id)->count());
        });

        // Precio manual de un día (el calendario día a día): sale marcado.
        $this->in(fn () => DailyRate::create(['property_id' => $this->pid(), 'unit_type_id' => $this->typeId(), 'date' => '2027-03-08', 'price' => 99]));
        $this->get($this->url('/configuracion/precios?year=2027'))->assertInertia(fn (Assert $p) => $p
            ->where('days.2027-03-05', $alta->id)
            ->where('days.2027-03-04', $media->id)
            ->missing('days.2027-03-31')
            ->where('manual.2027-03-08', 1)
            ->where('seasons.0.name', 'Alta')
            ->where('seasons.0.days', 2));

        $this->put($this->url("/configuracion/precios/temporadas/{$alta->id}"), ['name' => 'Alta 2027', 'color' => '#9b59b6'])->assertSessionHasNoErrors();
        $this->delete($this->url("/configuracion/precios/temporadas/{$media->id}"))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame([2, 'Alta 2027'], [PriceSeasonDay::count(), PriceSeason::sole()->name]));
    }

    public function test_la_tarifa_base_pone_el_precio_de_cada_temporada(): void
    {
        $alta = $this->season('Alta');
        $this->post($this->url('/configuracion/precios/pintar'), ['property_id' => $this->pid(), 'price_season_id' => $alta->id, 'from' => '2027-03-05', 'to' => '2027-03-06']);
        $this->in(fn () => $this->a['units'][1]->unitType->update(['capacity' => 4, 'included_guests' => 2, 'extra_adult' => 20, 'extra_child' => 10]));

        $this->saveTariff('base', [['price_season_id' => $alta->id, 'unit_type_id' => $this->typeId(), 'price' => '150', 'extra_adult' => '30', 'extra_child' => '']])->assertSessionHasNoErrors();
        $this->saveTariff('base', [['price_season_id' => $alta->id, 'unit_type_id' => $this->typeId(), 'price' => '-5']])->assertSessionHasErrors('prices.0.price');

        // Jueves sin temporada (100); viernes y sábado de temporada alta (150 + 20 %).
        $q = $this->quote();
        $this->assertSame(['100.00', '180.00', '180.00'], array_column($q['nights'], 'price'));
        $this->assertSame([null, 'Alta', 'Alta'], array_column($q['nights'], 'season'));
        // Un adulto de más: 20 sin temporada (el de la tipología), 30 en la alta.
        $this->assertSame(['120.00', '210.00', '210.00'], array_column($this->quote(adults: 3)['nights'], 'price'));

        $this->get($this->url('/configuracion/precios/tarifas'))->assertInertia(fn (Assert $p) => $p
            ->component('Prices/Tariffs')
            ->where('tariff', 'base')
            ->where("prices.base.{$alta->id}.{$this->typeId()}.price", '150.00')
            ->where("prices.base.{$alta->id}.{$this->typeId()}.extra_child", null)
            ->has('channels', 5));

        // Vaciar una celda la borra.
        $this->saveTariff('base', [['price_season_id' => $alta->id, 'unit_type_id' => $this->typeId(), 'price' => '', 'extra_adult' => '', 'extra_child' => '']])->assertSessionHasNoErrors();
        $this->in(fn () => $this->assertSame(0, TariffPrice::count()));
    }

    public function test_los_canales_van_enlazados_a_la_base_o_con_precios_propios(): void
    {
        $alta = $this->season('Alta');
        $this->post($this->url('/configuracion/precios/pintar'), ['property_id' => $this->pid(), 'price_season_id' => $alta->id, 'from' => '2027-03-01', 'to' => '2027-03-31']);
        $row = fn (?string $price) => [['price_season_id' => $alta->id, 'unit_type_id' => $this->typeId(), 'price' => $price]];
        $this->saveTariff('base', $row('100'));

        // Sin configurar, un canal cobra la base.
        $this->assertSame('340.00', $this->quote('booking')['total']); // 100 + 120 + 120

        // Booking.com enlazada: base + 15 %, con su comisión.
        $this->saveTariff('booking', [], ['percent' => 15, 'own_prices' => false, 'commission_percent' => 18])->assertSessionHasNoErrors();
        $this->assertSame('391.00', $this->quote('booking')['total']);
        $this->assertSame('340.00', $this->quote('direct')['total']);
        $this->in(fn () => $this->assertSame('18.00', (string) ChannelTariff::where('channel', 'booking')->sole()->commission_percent));

        // Motor de reservas con precio propio: 90 (y el fin de semana encima).
        $this->saveTariff('web', $row('90'), ['percent' => 0, 'own_prices' => true])->assertSessionHasNoErrors();
        $q = $this->quote('web');
        $this->assertSame(['90.00', '108.00', '108.00'], array_column($q['nights'], 'price'));
        $this->assertSame('channel', $q['nights'][0]['source']);

        // Un precio manual manda también en los canales enlazados (con su %).
        $this->in(fn () => DailyRate::create(['property_id' => $this->pid(), 'unit_type_id' => $this->typeId(), 'date' => '2027-03-04', 'price' => 200]));
        $this->assertSame('230.00', $this->quote('booking')['nights'][0]['price']);
        $this->assertSame('200.00', $this->quote('web')['nights'][0]['price']); // el precio manual, sin el precio propio de la temporada
    }

    public function test_una_reserva_de_un_canal_se_cobra_con_su_tarifa(): void
    {
        $this->saveTariff('airbnb', [], ['percent' => 10, 'own_prices' => false, 'commission_percent' => 15]);
        $this->post($this->url('/reservas'), ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-05-03', 'departure' => '2027-05-05', 'holder_name' => 'Ane', 'adults' => 2, 'channel' => 'airbnb'])->assertSessionHasNoErrors();
        $this->in(fn () => $this->assertSame('220.00', (string) Reservation::where('holder_name', 'Ane')->sole()->total)); // lunes y martes: 110 + 110

        $this->getJson($this->url('/presupuesto?unit_id='.$this->a['units'][1]->id.'&arrival=2027-05-03&departure=2027-05-05&adults=2&channel=airbnb'))
            ->assertOk()->assertJsonPath('plans.0.total', '220.00');
    }

    public function test_costes_con_iva_por_estancia_noche_o_persona(): void
    {
        $base = ['property_id' => $this->pid(), 'unit_type_id' => null, 'name' => 'Limpieza', 'amount' => '10', 'vat_percent' => '10', 'per' => 'stay'];
        $this->post($this->url('/configuracion/precios/costes'), $base)->assertSessionHasNoErrors();
        $this->post($this->url('/configuracion/precios/costes'), ['per' => 'semana'] + $base)->assertSessionHasErrors('per');
        $this->post($this->url('/configuracion/precios/costes'), ['amount' => '-1'] + $base)->assertSessionHasErrors('amount');
        $this->post($this->url('/configuracion/precios/costes'), ['name' => 'Amenities', 'amount' => '2', 'vat_percent' => '21', 'per' => 'guest_night', 'unit_type_id' => $this->typeId()] + $base)->assertSessionHasNoErrors();

        [$cleaning, $amenities] = $this->in(fn () => [UnitCost::where('name', 'Limpieza')->sole(), UnitCost::where('name', 'Amenities')->sole()]);
        $this->assertSame(11.0, $cleaning->forStay(3, 2));
        $this->assertSame(14.52, round($amenities->forStay(3, 2), 2)); // 2,42 × 3 noches × 2 personas

        $this->get($this->url('/configuracion/precios/costes'))->assertInertia(fn (Assert $p) => $p
            ->component('Prices/Costs')
            ->has('costs', 2)
            ->where('costs.1.gross', '11.00'));

        $this->put($this->url("/configuracion/precios/costes/{$cleaning->id}"), ['name' => 'Limpieza', 'amount' => '12', 'vat_percent' => '10', 'per' => 'stay'])->assertSessionHasNoErrors();
        $this->in(fn () => $this->assertSame('12.00', (string) $cleaning->fresh()->amount));
        $this->delete($this->url("/configuracion/precios/costes/{$cleaning->id}"))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(1, UnitCost::count()));
    }

    public function test_solo_quien_gestiona_precios_y_en_sus_alojamientos(): void
    {
        $recepcion = $this->in(fn () => User::create(['name' => 'Rec', 'email' => 'rec@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($recepcion)->get($this->url('/configuracion/precios'))->assertForbidden();
        $this->actingAs($recepcion)->put($this->url('/configuracion/precios/tarifas'), ['property_id' => $this->pid(), 'tariff' => 'base'])->assertForbidden();

        // Otra empresa no ve las temporadas de esta.
        $this->actingAs($this->a['user']);
        $this->season('Alta');
        $b = $this->makeTenantWithData('b');
        $this->actingAs($b['user'])->delete("http://b.pms.test/configuracion/precios/temporadas/{$this->in(fn () => PriceSeason::sole()->id)}")->assertNotFound();
        $this->in(fn () => $this->assertSame(1, PriceSeason::count()));
    }

    public function test_la_migracion_pasa_los_precios_de_las_temporadas_antiguas(): void
    {
        $type = $this->typeId();
        $this->in(function () use ($type) {
            DB::table('rate_seasons')->insert([
                ['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->a['tenant']->id, 'property_id' => $this->pid(), 'unit_type_id' => null, 'name' => 'Verano', 'starts_on' => '2027-07-01', 'ends_on' => '2027-08-31', 'price' => null, 'percent' => 25, 'min_stay' => null, 'closed_to_arrival' => false, 'closed_to_departure' => false, 'created_at' => now(), 'updated_at' => now()],
                ['id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->a['tenant']->id, 'property_id' => $this->pid(), 'unit_type_id' => null, 'name' => 'Feria', 'starts_on' => '2027-08-10', 'ends_on' => '2027-08-12', 'price' => 200, 'percent' => null, 'min_stay' => 3, 'closed_to_arrival' => false, 'closed_to_departure' => false, 'created_at' => now(), 'updated_at' => now()],
            ]);
            $migration = require database_path('migrations/2027_01_05_100000_prices_ari.php');
            $tenantId = $this->a['tenant']->id;
            (fn () => $this->moveSeasonPrices($tenantId))->call($migration);

            $this->assertSame(['Feria', 'Verano'], PriceSeason::orderBy('name')->pluck('name')->all());
            $prices = TariffPrice::get()->mapWithKeys(fn ($p) => [PriceSeason::find($p->price_season_id)->name => (string) $p->price]);
            $this->assertSame(['Feria' => '200.00', 'Verano' => '125.00'], $prices->sortKeys()->all());
            $this->assertSame(62, PriceSeasonDay::count());
            $feria = PriceSeason::where('name', 'Feria')->sole()->id;
            $this->assertSame(3, PriceSeasonDay::where('price_season_id', $feria)->count()); // la más corta manda

            // Verano (solo precio) se borra; Feria se queda con su restricción y sin precio.
            $this->assertSame([['Feria', null, null, 3]], RateSeason::get()->map(fn ($s) => [$s->name, $s->price, $s->percent, $s->min_stay])->all());
        });
        $this->assertSame('250.00', $this->in(fn () => app(RateEngine::class)->quote($this->a['units'][1]->fresh(), '2027-08-04', '2027-08-06', 2, 0)['total'])); // mié 125 + jue 125
    }

    public function test_restricciones_por_periodos_en_el_calendario(): void
    {
        $pid = $this->pid();
        $r = fn (array $x) => $this->post($this->url('/configuracion/precios/restricciones'), ['property_id' => $pid, 'starts_on' => '2027-05-01', 'ends_on' => '2027-05-15', 'min_stay' => 4, ...$x]);

        $r([])->assertSessionHasNoErrors();
        $r(['min_stay' => 1])->assertSessionHasErrors('min_stay'); // sin nada que restringir
        $r(['ends_on' => '2027-04-01'])->assertSessionHasErrors('ends_on');
        // Solapada y más corta: manda la estancia mínima más alta; cierre a llegadas solo de la tipología.
        $r(['starts_on' => '2027-05-10', 'ends_on' => '2027-05-12', 'min_stay' => 2, 'closed_to_arrival' => true, 'unit_type_id' => $this->typeId(), 'name' => 'Feria'])->assertSessionHasNoErrors();

        $this->in(fn () => $this->assertSame(['Mínimo 4 noches', 'Feria'], RateSeason::orderBy('starts_on')->pluck('name')->all()));
        $this->get($this->url('/configuracion/precios/restricciones?year=2027'))->assertInertia(fn (Assert $p) => $p
            ->component('Prices/Restrictions')
            ->where('days.2027-05-01.min', 4)
            ->where('days.2027-05-11.min', 4)
            ->where('days.2027-05-11.cta', false) // sin elegir tipología: solo las de todas
            ->missing('days.2027-05-16')
            ->has('periods', 2));
        $this->get($this->url("/configuracion/precios/restricciones?year=2027&type={$this->typeId()}"))
            ->assertInertia(fn (Assert $p) => $p->where('days.2027-05-11.cta', true)->where('days.2027-05-11.min', 4));

        // En la reserva: llegar el 10 por 2 noches incumple el mínimo.
        $this->assertNotEmpty($this->in(fn () => app(RateEngine::class)->quote($this->a['units'][1]->fresh(), '2027-05-05', '2027-05-07', 2, 0)['violations']));

        // Quitar del 5 al 8: el periodo de todas se parte en dos; la de la tipología no se toca.
        $this->post($this->url('/configuracion/precios/restricciones/quitar'), ['property_id' => $pid, 'from' => '2027-05-05', 'to' => '2027-05-08'])->assertSessionHasNoErrors();
        $this->in(function () {
            $all = RateSeason::whereNull('unit_type_id')->orderBy('starts_on')->get()
                ->map(fn ($s) => [$s->starts_on->toDateString(), $s->ends_on->toDateString(), $s->min_stay])->all();
            $this->assertSame([['2027-05-01', '2027-05-04', 4], ['2027-05-09', '2027-05-15', 4]], $all);
            $this->assertSame(1, RateSeason::whereNotNull('unit_type_id')->count());
        });
        $this->assertSame([], $this->in(fn () => app(RateEngine::class)->quote($this->a['units'][1]->fresh(), '2027-05-05', '2027-05-07', 2, 0)['violations']));

        // Quitar de la tipología el periodo entero lo borra; editar y borrar uno.
        $this->post($this->url('/configuracion/precios/restricciones/quitar'), ['property_id' => $pid, 'unit_type_id' => $this->typeId(), 'from' => '2027-05-01', 'to' => '2027-05-31']);
        $first = $this->in(fn () => RateSeason::orderBy('starts_on')->first());
        $this->put($this->url("/configuracion/precios/restricciones/{$first->id}"), ['starts_on' => '2027-05-01', 'ends_on' => '2027-05-04', 'min_stay' => 3, 'name' => 'Puente'])->assertSessionHasNoErrors();
        $this->in(fn () => $this->assertSame([3, 'Puente', 2], [$first->fresh()->min_stay, $first->fresh()->name, RateSeason::count()]));
        $this->delete($this->url("/configuracion/precios/restricciones/{$first->id}"))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(1, RateSeason::count()));

        // Recepción (sin permiso de precios) no entra.
        $rec = $this->in(fn () => User::create(['name' => 'Rec', 'email' => 'rec2@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($rec)->post($this->url('/configuracion/precios/restricciones'), ['property_id' => $pid, 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-02', 'min_stay' => 3])->assertForbidden();
    }
}
