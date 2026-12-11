<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Housekeeping\Models\HousekeepingNote;
use App\Modules\Housekeeping\Models\HousekeepingTask;
use App\Modules\Properties\Models\Unit;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Parte diario de gobernanta: situación de cada unidad, tareas (quién y cuándo) y grifos. */
class HousekeepingReportTest extends TestCase
{
    private array $a;
    private User $maid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // A1 con reserva del 1 al 4 de marzo de 2027 (2 adultos); A2 libre
        $this->maid = $this->in(function () {
            Unit::query()->update(['created_at' => '2027-02-01 10:00:00']);

            return User::create(['name' => 'Rosa Limpieza', 'email' => 'rosa@a.test', 'password' => 'secret-pass', 'role' => 'limpieza', 'all_properties' => true]);
        });
        $this->actingAs($this->maid);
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

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    /** Filas del parte de ese día, por nombre de unidad. */
    private function rows(string $date): array
    {
        $rows = [];
        $this->get($this->url("/housekeeping/report?date={$date}"))->assertOk()
            ->assertInertia(function (AssertableInertia $p) use (&$rows) {
                $p->component('HousekeepingReport');
                $rows = collect($p->toArray()['props']['rows'])->keyBy('name')->all();
            });

        return $rows;
    }

    public function test_situacion_personas_entradas_y_salidas(): void
    {
        Carbon::setTestNow('2027-03-01 09:00:00');

        $r = $this->rows('2027-03-01');
        $this->assertSame('reserved', $r['A1']['state']);
        $this->assertSame(['pax' => 2, 'eta' => null], $r['A1']['arrival']);
        $this->assertSame('free', $r['A2']['state']);

        $r = $this->rows('2027-03-02');
        $this->assertSame(['occupied', 2, null], [$r['A1']['state'], $r['A1']['pax'], $r['A1']['arrival']]);

        $r = $this->rows('2027-03-04');
        $this->assertSame(['free', ['pax' => 2]], [$r['A1']['state'], $r['A1']['departure']]);

        $this->in(fn () => Unit::where('name', 'A2')->update(['maintenance' => true, 'maintenance_reason' => 'Caldera']));
        $r = $this->rows('2027-03-04');
        $this->assertSame(['blocked', 'Caldera'], [$r['A2']['state'], $r['A2']['maintenance_reason']]);
    }

    public function test_cada_tarea_apunta_quien_y_cuando_y_se_puede_desmarcar(): void
    {
        $unit = $this->a['units'][0];
        Carbon::setTestNow('2027-03-02 10:25:00');

        $this->put($this->url("/housekeeping/report/{$unit->id}/task"), ['date' => '2027-03-02', 'task' => 'towels', 'done' => true])->assertRedirect();
        $this->put($this->url("/housekeeping/report/{$unit->id}/task"), ['date' => '2027-03-02', 'task' => 'towels', 'done' => true]); // doble clic

        $task = $this->in(fn () => HousekeepingTask::sole());
        $this->assertSame(['towels', '2027-03-02', 'Rosa Limpieza', $this->maid->id], [$task->task, $task->date, $task->user_name, $task->user_id]);
        $done = $this->rows('2027-03-02')['A1']['tasks'];
        $this->assertSame('Rosa Limpieza', $done['towels']['user']);
        $this->assertStringStartsWith('2027-03-02T10:25', $done['towels']['at']);

        $this->put($this->url("/housekeeping/report/{$unit->id}/task"), ['date' => '2027-03-02', 'task' => 'towels', 'done' => false]);
        $this->assertSame(0, $this->in(fn () => HousekeepingTask::count()));

        // Ni días futuros ni tareas inventadas.
        $this->put($this->url("/housekeeping/report/{$unit->id}/task"), ['date' => '2027-03-03', 'task' => 'towels', 'done' => true])->assertSessionHasErrors('date');
        $this->put($this->url("/housekeeping/report/{$unit->id}/task"), ['date' => '2027-03-02', 'task' => 'pintar', 'done' => true])->assertSessionHasErrors('task');
        $this->assertSame(0, $this->in(fn () => HousekeepingTask::count()));
    }

    public function test_grifos_pendientes_tras_los_dias_sin_alquilar_configurados(): void
    {
        Carbon::setTestNow('2027-03-20 08:00:00');

        // A1 sale el 4 de marzo: el 10 lleva 6 días vacía y el 11, 7 (el valor por defecto).
        $this->assertFalse($this->rows('2027-03-02')['A1']['faucets_due']); // ocupada
        $this->assertFalse($this->rows('2027-03-10')['A1']['faucets_due']);
        $r = $this->rows('2027-03-11');
        $this->assertSame([true, 7], [$r['A1']['faucets_due'], $r['A1']['idle_days']]);
        // A2 nunca se ha alquilado: cuenta desde el alta.
        $this->assertTrue($this->rows('2027-02-08')['A2']['faucets_due']);
        $this->assertFalse($this->rows('2027-02-07')['A2']['faucets_due']);

        // Abrir los grifos reinicia la cuenta.
        $unit = $this->a['units'][0];
        $this->put($this->url("/housekeeping/report/{$unit->id}/task"), ['date' => '2027-03-11', 'task' => 'faucets', 'done' => true]);
        $this->assertFalse($this->rows('2027-03-12')['A1']['faucets_due']);
        $this->assertTrue($this->rows('2027-03-18')['A1']['faucets_due']);

        // Días configurables por alojamiento (0 = nunca).
        $this->in(fn () => $this->a['property']->forceFill(['faucets_idle_days' => 10])->save());
        $this->assertFalse($this->rows('2027-03-18')['A1']['faucets_due']);
        $this->in(fn () => $this->a['property']->forceFill(['faucets_idle_days' => 0])->save());
        $this->assertFalse($this->rows('2027-03-01')['A2']['faucets_due']);
    }

    public function test_hora_prevista_y_observaciones(): void
    {
        $unit = $this->a['units'][1];
        Carbon::setTestNow('2027-03-01 09:00:00');

        // Se puede preparar el parte de mañana.
        $this->put($this->url("/housekeeping/report/{$unit->id}/note"), ['date' => '2027-03-02', 'planned_time' => '11:30', 'note' => 'Cuna'])->assertRedirect();
        $r = $this->rows('2027-03-02')['A2'];
        $this->assertSame(['11:30', 'Cuna'], [$r['planned_time'], $r['note']]);
        $this->assertNull($this->rows('2027-03-01')['A2']['note']);

        $this->put($this->url("/housekeeping/report/{$unit->id}/note"), ['date' => '2027-03-02', 'planned_time' => '25:00'])->assertSessionHasErrors('planned_time');
        $this->put($this->url("/housekeeping/report/{$unit->id}/note"), ['date' => '2027-03-02', 'planned_time' => null, 'note' => null]);
        $this->assertSame(0, $this->in(fn () => HousekeepingNote::count()));
    }

    public function test_otra_cuenta_y_roles_sin_limpieza_no_entran(): void
    {
        $b = $this->makeTenantWithData('b');
        Carbon::setTestNow('2027-03-02 09:00:00');

        // La unidad de otra cuenta no existe para esta.
        $this->put($this->url("/housekeeping/report/{$b['units'][0]->id}/task"), ['date' => '2027-03-02', 'task' => 'towels', 'done' => true])->assertNotFound();

        $accountant = $this->in(fn () => User::create(['name' => 'Conta', 'email' => 'conta@a.test', 'password' => 'secret-pass', 'role' => 'contabilidad', 'all_properties' => true]));
        $this->actingAs($accountant)->get($this->url('/housekeeping/report'))->assertForbidden();
    }
}
