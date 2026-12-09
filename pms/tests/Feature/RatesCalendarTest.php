<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Properties\Models\Property;
use App\Modules\Channels\ChannelManager;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Rates\Models\DailyRate;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Reservations\Pricing;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Calendario de precios: precio fijado por tipología y fecha. En RateEngine
 * manda sobre la base, la temporada y el fin de semana; las personas de más
 * y el plan de tarifa se aplican encima.
 */
class RatesCalendarTest extends TestCase
{
    private array $a;
    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        $this->h = ['X-Tenant' => 'a', 'Authorization' => 'Bearer '.$this->tokenFor($this->a['user'], $this->a['tenant'])];
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function typeId(): string
    {
        return $this->a['units'][0]->unit_type_id;
    }

    /** @param array<string, mixed> $extra */
    private function setRates(string $from, string $to, ?float $price, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->post($this->url('/configuracion/precios'), [
            'property_id' => $this->a['property']->id,
            'unit_type_ids' => [$this->typeId()],
            'from' => $from,
            'to' => $to,
            'weekdays' => [1, 2, 3, 4, 5, 6, 7],
            'price' => $price,
            ...$extra,
        ]);
    }

    public function test_el_calendario_manda_y_las_noches_sin_precio_usan_el_de_por_defecto(): void
    {
        $this->actingAs($this->a['user']);
        // Jueves 4 y viernes 5 de marzo de 2027 a 130 €; el sábado 6 sigue por defecto (100 + 20 %).
        $this->setRates('2027-03-04', '2027-03-05', 130)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->postJson('/api/reservations', ['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-04', 'departure' => '2027-03-07', 'holder_name' => 'X'], $this->h)
            ->assertCreated()->assertJsonPath('total', '380.00');
    }

    public function test_el_calendario_manda_sobre_el_precio_propio_de_la_unidad(): void
    {
        $this->actingAs($this->a['user']);
        $u = $this->a['units'][1];
        $this->as(fn () => $u->update(['base_rate' => 150]));
        $this->setRates('2027-03-04', '2027-03-04', 90)->assertSessionHasNoErrors();

        // Jueves 90 (calendario) + viernes 180 (precio propio 150 + 20 %).
        $this->assertSame('270.00', $this->as(fn () => app(Pricing::class)->quote($u->fresh(), '2027-03-04', '2027-03-06')));
    }

    public function test_solo_se_cambian_los_dias_de_la_semana_elegidos(): void
    {
        $this->actingAs($this->a['user']);
        // Una semana de lunes a domingo, solo viernes y sábado.
        $this->setRates('2027-03-01', '2027-03-07', 200, ['weekdays' => [5, 6]])->assertSessionHasNoErrors();

        $this->as(function () {
            $this->assertSame(['2027-03-05', '2027-03-06'], DailyRate::orderBy('date')->get()->map(fn ($r) => $r->date->toDateString())->all());
        });
    }

    public function test_un_precio_nuevo_sustituye_al_anterior_y_vacio_vuelve_al_de_por_defecto(): void
    {
        $this->actingAs($this->a['user']);
        $this->setRates('2027-03-01', '2027-03-10', 120)->assertSessionHasNoErrors();
        $this->setRates('2027-03-05', '2027-03-06', 140)->assertSessionHasNoErrors();
        $this->setRates('2027-03-10', '2027-03-10', null)->assertSessionHasNoErrors();

        $this->as(function () {
            $this->assertSame(9, DailyRate::count());
            $this->assertSame('140.00', DailyRate::where('date', '2027-03-05')->value('price'));
            $this->assertNull(DailyRate::where('date', '2027-03-10')->first());
        });
    }

    public function test_valida_el_rango_y_los_dias(): void
    {
        $this->actingAs($this->a['user']);
        $this->setRates('2027-03-10', '2027-03-01', 100)->assertSessionHasErrors('to');
        $this->setRates('2027-01-01', '2029-12-31', 100)->assertSessionHasErrors('to');
        // Lunes 1 de marzo, pero solo domingos: ninguna noche.
        $this->setRates('2027-03-01', '2027-03-01', 100, ['weekdays' => [7]])->assertSessionHasErrors('weekdays');
        $this->setRates('2027-03-01', '2027-03-01', -5)->assertSessionHasErrors('price');
        $this->as(fn () => $this->assertSame(0, DailyRate::count()));
    }

    public function test_mover_una_reserva_recalcula_con_el_calendario(): void
    {
        $this->actingAs($this->a['user']);
        $this->setRates('2027-04-05', '2027-04-07', 80)->assertSessionHasNoErrors();
        $r = $this->a['reservation'];

        $this->patchJson("/api/reservations/{$r->id}/move", ['unit_id' => $r->unit_id, 'arrival' => '2027-04-05', 'departure' => '2027-04-08'], $this->h)
            ->assertOk();
        $this->assertSame('240.00', $this->as(fn () => $r->fresh()->total));
    }

    private function quoteUrl(string $arrival, string $departure): string
    {
        return $this->url('/presupuesto?'.http_build_query(['unit_id' => $this->a['units'][0]->id, 'arrival' => $arrival, 'departure' => $departure, 'adults' => 2]));
    }

    public function test_presupuesto_para_el_formulario_de_nueva_reserva(): void
    {
        $this->actingAs($this->a['user']);
        $this->setRates('2027-03-04', '2027-03-04', 75)->assertSessionHasNoErrors();

        $this->getJson($this->quoteUrl('2027-03-04', '2027-03-06'))
            ->assertOk()
            ->assertJsonPath('plans.0.total', '195.00')
            ->assertJsonPath('plans.0.nights.0.price', '75.00')
            ->assertJsonPath('plans.0.nights.0.source', 'calendar')
            ->assertJsonPath('plans.0.nights.1.price', '120.00')
            ->assertJsonPath('plans.0.nights.1.source', 'base');
    }

    public function test_el_calendario_manda_sobre_la_temporada_y_el_plan_se_aplica_encima(): void
    {
        $this->actingAs($this->a['user']);
        $this->as(function () {
            // Restricción: 2 noches mínimas.
            RateSeason::create(['property_id' => $this->a['property']->id, 'name' => 'Puente', 'starts_on' => '2027-03-04', 'ends_on' => '2027-03-06', 'min_stay' => 2]);
            RatePlan::create(['property_id' => $this->a['property']->id, 'name' => 'Con desayuno', 'per_guest' => 10, 'is_default' => true]);
        });
        $this->paintSeason($this->a['tenant'], $this->a['property']->id, 'Puente', '2027-03-04', '2027-03-06', [$this->typeId() => 200]);
        // El viernes 5 fijado a 150: sin temporada ni recargo de fin de semana.
        $this->setRates('2027-03-05', '2027-03-05', 150)->assertSessionHasNoErrors();

        // Jueves 200 (temporada) + viernes 150 (calendario), más 2 personas × 10 € cada noche.
        $this->getJson($this->quoteUrl('2027-03-04', '2027-03-06'))
            ->assertOk()
            ->assertJsonPath('plans.0.total', '390.00')
            ->assertJsonPath('plans.0.nights.0.source', 'season')
            ->assertJsonPath('plans.0.nights.1.price', '170.00')
            ->assertJsonPath('plans.0.nights.1.source', 'calendar');

        // Las restricciones siguen viniendo de la temporada.
        $this->getJson($this->quoteUrl('2027-03-05', '2027-03-06'))->assertOk()->assertJsonCount(1, 'violations');
    }

    public function test_los_cambios_del_calendario_llegan_a_channex(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        config(['services.channex.api_key' => null, 'services.channex.horizon' => 60]);
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $conn = $this->as(function () {
            $conn = app(ChannelManager::class)->connect($this->a['property']);
            app(ChannelManager::class)->pushPending($conn);

            return $conn;
        });

        $this->actingAs($this->a['user']);
        $this->setRates('2027-02-10', '2027-02-11', 133)->assertSessionHasNoErrors();
        $this->as(fn () => $this->assertSame(1, app(ChannelManager::class)->pushPending($conn->fresh())));

        $sent = app(ChannexApi::class)->last($conn->channex_property_id, 'restrictions');
        $this->assertSame('2027-02-10', $sent[0]['date_from']);
        $this->assertSame('2027-02-11', $sent[0]['date_to']);
        $this->assertSame('133.00', $sent[0]['rate']);
    }

    public function test_pantalla_de_tarifas(): void
    {
        $this->actingAs($this->a['user']);
        $this->setRates('2027-03-02', '2027-03-02', 99)->assertSessionHasNoErrors();

        $this->get($this->url('/configuracion/precios/calendario?from=2027-03-01&days=14'))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Rates')
                ->where('from', '2027-03-01')
                ->has('unit_types', 1)
                ->where('unit_types.0.units', 2)
                ->where("cells.{$this->a['property']->id}:{$this->typeId()}.2027-03-02.price", '99.00')
                ->where("cells.{$this->a['property']->id}:{$this->typeId()}.2027-03-02.source", 'calendar')
                ->where("cells.{$this->a['property']->id}:{$this->typeId()}.2027-03-05.price", '120.00')
                ->where("cells.{$this->a['property']->id}:{$this->typeId()}.2027-03-05.source", 'base')
                ->where("cells.{$this->a['property']->id}:{$this->typeId()}.2027-03-05.min_stay", 1));
    }

    public function test_permisos_gerente_si_recepcion_no(): void
    {
        [$gerente, $recepcion] = $this->as(fn () => [
            User::create(['name' => 'G', 'email' => 'g@a.test', 'password' => 'secret-pass', 'role' => 'gerente', 'all_properties' => true]),
            User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]),
        ]);

        $this->actingAs($recepcion);
        $this->get($this->url('/configuracion/precios'))->assertForbidden();
        $this->setRates('2027-03-01', '2027-03-01', 50)->assertForbidden();
        // Recepción sí ve el presupuesto al crear una reserva.
        $this->getJson($this->quoteUrl('2027-03-01', '2027-03-02'))
            ->assertOk()->assertJsonPath('plans.0.total', '100.00');

        $this->actingAs($gerente);
        $this->get($this->url('/configuracion/precios'))->assertOk();
        $this->setRates('2027-03-01', '2027-03-01', 50)->assertSessionHasNoErrors();
        // Sin acceso al resto de Configuración: solo a los precios.
        $this->get($this->url('/configuracion'))->assertForbidden();
        // La dirección antigua lleva a la nueva, con sus parámetros.
        $this->get($this->url('/tarifas?from=2027-03-01&days=14'))->assertRedirect($this->url('/configuracion/precios/calendario?days=14&from=2027-03-01'));
    }

    public function test_no_se_tocan_las_tarifas_de_un_alojamiento_no_asignado(): void
    {
        $other = $this->as(fn () => Property::create(['name' => 'Otro', 'legal_entity_id' => $this->a['property']->legal_entity_id]));
        $gerente = $this->as(function () use ($other) {
            $u = User::create(['name' => 'G', 'email' => 'g2@a.test', 'password' => 'secret-pass', 'role' => 'gerente', 'all_properties' => false]);
            $u->properties()->attach($other->id, ['tenant_id' => $this->a['tenant']->id]);

            return $u;
        });

        $this->actingAs($gerente);
        $this->setRates('2027-03-01', '2027-03-01', 50)->assertNotFound();
        $this->getJson($this->quoteUrl('2027-03-01', '2027-03-02'))->assertNotFound();
        $this->as(fn () => $this->assertSame(0, DailyRate::count()));
    }

    public function test_no_se_ven_las_tarifas_de_otro_cliente(): void
    {
        $this->actingAs($this->a['user']);
        $this->setRates('2027-03-01', '2027-03-03', 120)->assertSessionHasNoErrors();
        $b = $this->makeTenantWithData('b');

        $this->ctx()->run($b['tenant'], function () use ($b) {
            $this->assertSame(0, DailyRate::count());
            $this->assertSame('300.00', app(Pricing::class)->quote($b['units'][0], '2027-03-01', '2027-03-04'));
        });
    }
}
