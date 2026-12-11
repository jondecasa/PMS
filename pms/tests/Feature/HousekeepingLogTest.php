<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Housekeeping\Models\HousekeepingLog;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Registro de limpieza: quién cambió cada unidad, qué día y a qué hora. */
class HousekeepingLogTest extends TestCase
{
    private array $a;
    private User $maid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        $this->maid = $this->ctx()->run($this->a['tenant'], fn () => User::create([
            'name' => 'Rosa Limpieza', 'email' => 'rosa@a.test', 'password' => 'secret-pass', 'role' => 'limpieza', 'all_properties' => true,
        ]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    private function logs(): \Illuminate\Support\Collection
    {
        return $this->ctx()->run($this->a['tenant'], fn () => HousekeepingLog::orderBy('created_at')->get());
    }

    public function test_cada_cambio_queda_apuntado_con_quien_y_cuando(): void
    {
        $unit = $this->a['units'][0];
        $this->actingAs($this->maid);

        Carbon::setTestNow('2027-03-04 09:15:00');
        $this->patch($this->url("/units/{$unit->id}/housekeeping"), ['status' => 'dirty'])->assertRedirect();
        Carbon::setTestNow('2027-03-04 10:40:00');
        $this->patch($this->url("/units/{$unit->id}/housekeeping"), ['status' => 'inspect']);
        Carbon::setTestNow('2027-03-04 11:05:00');
        $this->patch($this->url("/units/{$unit->id}/housekeeping"), ['status' => 'clean']);

        $logs = $this->logs();
        $this->assertSame([['clean', 'dirty'], ['dirty', 'inspect'], ['inspect', 'clean']], $logs->map(fn ($l) => [$l->from_status, $l->to_status])->all());
        $this->assertSame(['Rosa Limpieza'], $logs->pluck('user_name')->unique()->values()->all());
        $this->assertSame('2027-03-04 11:05', $logs->last()->created_at->format('Y-m-d H:i'));

        // El tablero muestra el último cambio de la unidad y el registro del día.
        $this->get($this->url('/housekeeping'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('day', '2027-03-04')
            ->has('log', 3)
            ->where('log.0.unit', 'A1')
            ->where('log.0.to', 'clean')
            ->where('log.0.user', 'Rosa Limpieza')
            ->where('units.0.last_change.user', 'Rosa Limpieza'));

        // Otro día: el registro de ese día (vacío).
        $this->get($this->url('/housekeeping?date=2027-03-03'))->assertInertia(fn ($p) => $p->where('day', '2027-03-03')->has('log', 0));
    }

    public function test_la_salida_del_huesped_deja_la_unidad_por_limpiar_en_el_registro(): void
    {
        $r = $this->a['reservation'];
        $this->ctx()->run($this->a['tenant'], fn () => $r->forceFill(['status' => Reservation::CHECKED_IN, 'paid' => $r->total])->save());

        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/checkout"))->assertSessionHas('success');

        $log = $this->logs()->sole();
        $this->assertSame('checkout', $log->source);
        $this->assertSame('dirty', $log->to_status);
        $this->assertSame($this->a['user']->name, $log->user_name);
    }

    public function test_el_registro_no_se_ve_desde_otro_cliente(): void
    {
        $b = $this->makeTenantWithData('b');
        $this->actingAs($this->maid)->patch($this->url("/units/{$this->a['units'][0]->id}/housekeeping"), ['status' => 'dirty']);

        $this->actingAs($b['user'])->get($this->url('/housekeeping', 'b'))->assertInertia(fn ($p) => $p->has('log', 0));
        $this->assertSame(0, $this->ctx()->run($b['tenant'], fn () => HousekeepingLog::count()));
    }
}
