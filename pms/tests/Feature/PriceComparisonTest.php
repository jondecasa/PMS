<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\RatePlan;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Comparador de precios: la misma estancia en cada plan y canal, neto tras comisión y avisos de paridad. */
class PriceComparisonTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 12:00:00');
        $this->a = $this->makeTenantWithData('a'); // Doble (2 pax, 100 €), A1 y A2
        $this->actingAs($this->a['user']);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    public function test_compara_planes_y_canales_con_neto_y_paridad(): void
    {
        $pid = $this->a['property']->id;
        $this->ctx()->run($this->a['tenant'], function () use ($pid) {
            ChannelTariff::create(['property_id' => $pid, 'channel' => 'web', 'percent' => 5, 'own_prices' => false, 'commission_percent' => 0]);
            ChannelTariff::create(['property_id' => $pid, 'channel' => 'booking', 'percent' => -5, 'own_prices' => false, 'commission_percent' => 15]);
            RatePlan::create(['property_id' => $pid, 'name' => 'Estándar', 'board' => 'none', 'refundable' => true, 'percent' => 0, 'per_guest' => 0, 'is_default' => true, 'active' => true, 'online' => true, 'sort' => 0]);
            RatePlan::create(['property_id' => $pid, 'name' => 'No reembolsable', 'board' => 'none', 'refundable' => false, 'percent' => -10, 'per_guest' => 0, 'is_default' => false, 'active' => true, 'online' => true, 'sort' => 1]);
        });

        // Lunes 15 y martes 16 de febrero: sin fin de semana.
        $this->get($this->url('/configuracion/precios/comparador?arrival=2027-02-15&nights=2&adults=2'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Prices/Compare')
            ->where('channels', fn ($c) => collect($c)->pluck('code')->all() === ['direct', 'web', 'booking'])
            ->has('rows', 2)
            ->where('rows.0.cells.direct.total', '200.00')
            ->where('rows.0.cells.web.total', '210.00')
            ->where('rows.0.cells.booking.total', '190.00')
            ->where('rows.0.cells.booking.net', '161.50')
            ->where('rows.0.cells.booking.per_night', '95.00')
            ->where('rows.0.parity', ['booking'])
            ->where('rows.1.cells.direct.total', '180.00')
            ->where('days.direct.2027-02-19', '120.00') // viernes: +20 %
            ->has('days.web', 14));

        // Más personas de las que caben: sin filas.
        $this->get($this->url('/configuracion/precios/comparador?arrival=2027-02-15&nights=2&adults=3'))->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }

    public function test_solo_quien_gestiona_precios(): void
    {
        $rec = $this->ctx()->run($this->a['tenant'], fn () => User::create(['name' => 'Rec', 'email' => 'rec@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($rec)->get($this->url('/configuracion/precios/comparador'))->assertForbidden();
    }
}
