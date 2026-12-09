<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Cash\Models\CashShift;
use App\Modules\Demo\DemoScenario;
use App\Modules\GuestEmails\Models\GuestEmailLog;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitPhoto;
use App\Modules\Reservations\Models\Guest;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Surveys\Models\Survey;
use RuntimeException;
use Tests\TestCase;

/** Regenerar una cuenta de demostración con las fechas de hoy. */
class DemoResetTest extends TestCase
{
    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        $this->b = $this->makeTenantWithData('b');
        config(['demo.enabled' => true, 'demo.tenants' => ['a']]);
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    public function test_el_propietario_regenera_la_demo_con_fechas_de_hoy(): void
    {
        $old = $this->a['reservation'];
        $this->actingAs($this->a['user'])->post($this->url("/reservas/{$old->id}/facturar"), ['type' => 'F2'])->assertSessionHasNoErrors();
        $oldInvoice = $this->ctx()->run($this->a['tenant'], fn () => Invoice::sole());

        $this->post($this->url('/configuracion/demo/regenerar'))->assertRedirect('/hoy')->assertSessionHas('success');

        $this->ctx()->run($this->a['tenant'], function () use ($old, $oldInvoice) {
            $this->assertNull(Reservation::find($old->id));
            $this->assertNull(Invoice::find($oldInvoice->id));
            $this->assertGreaterThan(5, Reservation::count());
            // Hay estancias en curso (en casa) y llegadas futuras, alrededor de hoy.
            $this->assertTrue(Reservation::where('status', Reservation::CHECKED_IN)->exists());
            $this->assertTrue(Reservation::where('arrival', '>', today()->toDateString())->exists());
            $this->assertSame(2, Unit::count()); // la configuración se mantiene
        });

        // La otra cuenta no se toca.
        $this->assertNotNull($this->ctx()->run($this->b['tenant'], fn () => Reservation::find($this->b['reservation']->id)));
    }

    public function test_la_demo_trae_contenido_en_todas_las_pantallas(): void
    {
        app(DemoScenario::class)->regenerate($this->a['tenant']);

        $this->ctx()->run($this->a['tenant'], function () {
            $today = today()->toDateString();
            // Una que sale hoy, un no presentado, una cancelada y estancias terminadas.
            $this->assertTrue(Reservation::where('departure', $today)->whereIn('status', [Reservation::CHECKED_IN, Reservation::CHECKED_OUT])->exists());
            foreach ([Reservation::NO_SHOW, Reservation::CANCELLED, Reservation::CHECKED_OUT] as $status) {
                $this->assertTrue(Reservation::where('status', $status)->exists(), $status);
            }
            $this->assertGreaterThan(0, Guest::count());
            $this->assertGreaterThan(0, Invoice::count());
            $this->assertTrue(Invoice::whereIn('type', ['R1', 'R5'])->exists(), 'rectificativa');
            $this->assertGreaterThan(0, CashShift::whereNotNull('closed_at')->count());
            $this->assertGreaterThan(0, Survey::whereNotNull('answered_at')->count());
            $this->assertGreaterThan(0, GuestEmailLog::count());
            $this->assertGreaterThan(0, UnitPhoto::count());
        });
        // Se puede regenerar otra vez sobre lo anterior.
        app(DemoScenario::class)->regenerate($this->a['tenant']);
        $this->assertSame(1, $this->ctx()->run($this->a['tenant'], fn () => Reservation::where('status', Reservation::NO_SHOW)->count()));
    }

    public function test_no_se_regenera_una_cuenta_que_no_es_demo(): void
    {
        $this->actingAs($this->b['user'])->post($this->url('/configuracion/demo/regenerar', 'b'))->assertNotFound();
        $this->assertNotNull($this->ctx()->run($this->b['tenant'], fn () => Reservation::find($this->b['reservation']->id)));

        $this->expectException(RuntimeException::class);
        app(DemoScenario::class)->regenerate($this->b['tenant']);
    }

    public function test_desactivado_no_hay_boton_ni_comando(): void
    {
        config(['demo.enabled' => false]);
        $this->actingAs($this->a['user'])->post($this->url('/configuracion/demo/regenerar'))->assertNotFound();
        $this->artisan('demo:reset', ['slug' => 'a'])->assertFailed();
    }

    public function test_el_comando_regenera_y_se_niega_con_cuentas_reales(): void
    {
        $this->artisan('demo:reset', ['slug' => 'a'])->assertSuccessful();
        $this->artisan('demo:reset', ['slug' => 'b'])->assertFailed();
        $this->assertNull($this->ctx()->run($this->a['tenant'], fn () => Reservation::find($this->a['reservation']->id)));
    }

    public function test_solo_el_propietario_ve_y_usa_el_boton(): void
    {
        $staff = $this->ctx()->run($this->a['tenant'], fn () => User::create([
            'name' => 'Recepción', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true,
        ]));
        $this->actingAs($staff)->post($this->url('/configuracion/demo/regenerar'))->assertForbidden();
        $this->actingAs($staff)->get($this->url('/hoy'))->assertInertia(fn ($p) => $p->where('demo', false));
        $this->actingAs($this->a['user'])->get($this->url('/hoy'))->assertInertia(fn ($p) => $p->where('demo', true));
    }
}
