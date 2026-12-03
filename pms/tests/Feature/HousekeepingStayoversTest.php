<?php

namespace Tests\Feature;

use App\Modules\Housekeeping\Models\HousekeepingLog;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Revisión nocturna: a las 4:00 las habitaciones ocupadas que no salen ese día pasan a «Por revisar». */
class HousekeepingStayoversTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // A1 con reserva del 1 al 4 de marzo de 2027; A2 libre
        $this->in(function () {
            $this->a['reservation']->forceFill(['status' => Reservation::CHECKED_IN, 'checked_in_at' => '2027-03-01 16:00:00'])->save();
            $this->a['property']->forceFill(['auto_inspect_stayovers' => true, 'timezone' => 'Europe/Madrid'])->save();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function hk(int $i): string
    {
        return $this->in(fn () => Unit::find($this->a['units'][$i]->id)->housekeeping_status);
    }

    /** Ejecuta el comando con la hora UTC indicada. */
    private function runAt(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        $this->artisan('housekeeping:stayovers')->assertSuccessful();
    }

    public function test_a_las_4_las_ocupadas_pasan_a_por_revisar_y_queda_en_el_registro(): void
    {
        $this->runAt('2027-03-02 03:00'); // 4:00 en Madrid (invierno, UTC+1)

        $this->assertSame('inspect', $this->hk(0)); // ocupada, no sale hoy
        $this->assertSame('clean', $this->hk(1));   // libre
        $log = $this->in(fn () => HousekeepingLog::sole());
        $this->assertSame(['clean', 'inspect', 'auto', null], [$log->from_status, $log->to_status, $log->source, $log->user_id]);
        $this->assertSame('2027-03-02', $this->in(fn () => $this->a['property']->fresh()->auto_inspect_last_run->toDateString()));
    }

    public function test_fuera_de_las_4_o_repetida_el_mismo_dia_no_hace_nada(): void
    {
        $this->runAt('2027-03-02 02:00'); // 3:00 en Madrid
        $this->assertSame('clean', $this->hk(0));

        $this->runAt('2027-03-02 03:00');
        $this->in(fn () => Unit::find($this->a['units'][0]->id)->forceFill(['housekeeping_status' => 'clean'])->save()); // ya revisada
        $this->runAt('2027-03-02 03:40'); // otra pasada en la misma hora
        $this->assertSame('clean', $this->hk(0));
    }

    public function test_no_toca_las_que_salen_hoy_ni_las_que_estan_por_limpiar(): void
    {
        $this->runAt('2027-03-04 03:00'); // día de salida
        $this->assertSame('clean', $this->hk(0));

        $this->in(fn () => Unit::find($this->a['units'][0]->id)->forceFill(['housekeeping_status' => 'dirty'])->save());
        $this->runAt('2027-03-03 03:00');
        $this->assertSame('dirty', $this->hk(0));
    }

    public function test_reservas_sin_check_in_no_cuentan(): void
    {
        $this->in(fn () => $this->a['reservation']->forceFill(['status' => Reservation::CONFIRMED])->save());
        $this->runAt('2027-03-02 03:00');
        $this->assertSame('clean', $this->hk(0));
    }

    public function test_desactivada_no_hace_nada(): void
    {
        $this->in(fn () => $this->a['property']->forceFill(['auto_inspect_stayovers' => false])->save());
        $this->runAt('2027-03-02 03:00');
        $this->assertSame('clean', $this->hk(0));
    }

    public function test_cada_alojamiento_usa_su_hora_local(): void
    {
        $this->in(fn () => $this->a['property']->forceFill(['timezone' => 'Atlantic/Canary'])->save());

        $this->runAt('2027-03-02 03:00'); // 4:00 en Madrid, 3:00 en Canarias
        $this->assertSame('clean', $this->hk(0));
        $this->runAt('2027-03-02 04:00'); // 4:00 en Canarias
        $this->assertSame('inspect', $this->hk(0));
    }

    public function test_se_activa_desde_la_configuracion_del_alojamiento(): void
    {
        $p = $this->a['property'];
        $data = ['name' => $p->name, 'type' => 'hotel', 'legal_entity_id' => $p->legal_entity_id];

        $this->actingAs($this->a['user'])->put("http://a.pms.test/configuracion/alojamientos/{$p->id}", $data + ['auto_inspect_stayovers' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->in(fn () => $p->fresh()->auto_inspect_stayovers));

        $this->put("http://a.pms.test/configuracion/alojamientos/{$p->id}", $data + ['auto_inspect_stayovers' => true]);
        $this->assertTrue($this->in(fn () => $p->fresh()->auto_inspect_stayovers));
        $this->get('http://a.pms.test/configuracion')->assertInertia(fn ($pg) => $pg->where('properties.0.auto_inspect_stayovers', true));
    }
}
