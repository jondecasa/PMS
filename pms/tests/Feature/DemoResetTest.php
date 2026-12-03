<?php

namespace Tests\Feature;

use App\Modules\Demo\DemoScenario;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Reservations\Models\Reservation;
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
        $this->assertSame(1, $this->ctx()->run($this->a['tenant'], fn () => Invoice::count()));

        $this->post($this->url('/configuracion/demo/regenerar'))->assertRedirect('/hoy')->assertSessionHas('success');

        $this->ctx()->run($this->a['tenant'], function () use ($old) {
            $this->assertNull(Reservation::find($old->id));
            $this->assertSame(0, Invoice::count());
            $this->assertGreaterThan(5, Reservation::count());
            // Hay estancias en curso (en casa) y llegadas futuras, alrededor de hoy.
            $this->assertTrue(Reservation::where('status', Reservation::CHECKED_IN)->exists());
            $this->assertTrue(Reservation::where('arrival', '>', today()->toDateString())->exists());
            $this->assertSame(2, \App\Modules\Properties\Models\Unit::count()); // la configuración se mantiene
        });

        // La otra cuenta no se toca.
        $this->assertNotNull($this->ctx()->run($this->b['tenant'], fn () => Reservation::find($this->b['reservation']->id)));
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
        $staff = $this->ctx()->run($this->a['tenant'], fn () => \App\Models\User::create([
            'name' => 'Recepción', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true,
        ]));
        $this->actingAs($staff)->post($this->url('/configuracion/demo/regenerar'))->assertForbidden();
        $this->actingAs($staff)->get($this->url('/hoy'))->assertInertia(fn ($p) => $p->where('demo', false));
        $this->actingAs($this->a['user'])->get($this->url('/hoy'))->assertInertia(fn ($p) => $p->where('demo', true));
    }
}
