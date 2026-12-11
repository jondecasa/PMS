<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Access\Roles;
use App\Modules\Cash\Models\CashShift;
use App\Modules\Demo\DemoScenario;
use App\Modules\Demo\DemoSpaces;
use App\Modules\GuestEmails\Models\GuestEmailLog;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitPhoto;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\PriceSeason;
use App\Modules\Rates\Models\PriceSeasonDay;
use App\Modules\Rates\Models\TariffPrice;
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
        config(['demo.enabled' => true, 'demo.tenants' => ['a'], 'demo.spaces' => ['apartments' => 'a', 'hotel' => 'b']]);
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    public function test_el_propietario_regenera_la_demo_con_fechas_de_hoy(): void
    {
        $old = $this->a['reservation'];
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$old->id}/invoice"), ['type' => 'F2'])->assertSessionHasNoErrors();
        $oldInvoice = $this->ctx()->run($this->a['tenant'], fn () => Invoice::sole());

        $this->post($this->url('/settings/demo/apartments'))->assertRedirect('/today')->assertSessionHas('success');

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
        $this->actingAs($this->b['user'])->post($this->url('/settings/demo/apartments', 'b'))->assertNotFound();
        $this->assertNotNull($this->ctx()->run($this->b['tenant'], fn () => Reservation::find($this->b['reservation']->id)));

        $this->expectException(RuntimeException::class);
        app(DemoScenario::class)->regenerate($this->b['tenant']);
    }

    public function test_desactivado_no_hay_boton_ni_comando(): void
    {
        config(['demo.enabled' => false]);
        $this->actingAs($this->a['user'])->post($this->url('/settings/demo/apartments'))->assertNotFound();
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
        $this->actingAs($staff)->post($this->url('/settings/demo/apartments'))->assertForbidden();
        $this->actingAs($staff)->get($this->url('/today'))->assertInertia(fn ($p) => $p->where('demo', false));
        $this->actingAs($this->a['user'])->get($this->url('/today'))->assertInertia(fn ($p) => $p->where('demo', true));
    }

    public function test_en_la_demo_se_cambia_de_usuario_con_el_desplegable(): void
    {
        $cleaner = $this->ctx()->run($this->a['tenant'], fn () => User::create([
            'name' => 'Limpieza', 'email' => 'l@a.test', 'password' => 'secret-pass', 'role' => 'limpieza', 'all_properties' => true,
        ]));
        $this->actingAs($this->a['user'])->get($this->url('/today'))
            ->assertInertia(fn ($p) => $p->has('demo_users', 2)->where('demo_users.0.role', 'Limpieza')->where('demo_users.1.role', 'Propietario')); // el propietario, el último

        // El propietario pasa a ser la limpiadora, y ella puede volver.
        $this->post($this->url('/demo/user'), ['user_id' => $cleaner->id])->assertRedirect('/housekeeping');
        $this->assertAuthenticatedAs($cleaner);
        $this->post($this->url('/demo/user'), ['user_id' => $this->a['user']->id])->assertRedirect('/today');
        $this->assertAuthenticatedAs($this->a['user']);

        // Un usuario de otra cuenta no se encuentra.
        $this->post($this->url('/demo/user'), ['user_id' => $this->b['user']->id])->assertNotFound();
        $this->assertAuthenticatedAs($this->a['user']);
    }

    public function test_fuera_de_la_demo_no_se_cambia_de_usuario(): void
    {
        $other = $this->ctx()->run($this->b['tenant'], fn () => User::create([
            'name' => 'Recepción', 'email' => 'r@b.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true,
        ]));
        $this->actingAs($this->b['user'])->get($this->url('/today', 'b'))->assertInertia(fn ($p) => $p->where('demo_users', []));
        $this->post($this->url('/demo/user', 'b'), ['user_id' => $other->id])->assertNotFound();
        $this->assertAuthenticatedAs($this->b['user']);
    }

    public function test_la_demo_trae_temporadas_y_tarifas_de_ejemplo_y_un_usuario_de_cada_perfil(): void
    {
        app(DemoScenario::class)->regenerate($this->a['tenant']);

        $this->ctx()->run($this->a['tenant'], function () {
            $this->assertSame(['Alta', 'Media', 'Baja'], PriceSeason::orderBy('sort')->pluck('name')->all());
            $this->assertGreaterThan(365, PriceSeasonDay::count());
            $this->assertSame(3, TariffPrice::count()); // una tipología × tres temporadas
            $this->assertTrue(ChannelTariff::where('channel', 'booking')->exists());
            foreach (array_keys(Roles::ROLES) as $role) {
                $this->assertTrue(User::where('role', $role)->exists(), $role);
            }
        });
    }

    public function test_el_boton_de_la_otra_demo_la_regenera_y_lleva_a_su_acceso(): void
    {
        // «Demo hotel» apunta a b: si b no es demo, no se toca.
        $this->actingAs($this->a['user'])->post($this->url('/settings/demo/hotel'))->assertNotFound();
        $this->assertNotNull($this->ctx()->run($this->b['tenant'], fn () => Reservation::find($this->b['reservation']->id)));

        config(['demo.tenants' => ['a', 'b']]);
        $this->post($this->url('/settings/demo/hotel'))->assertRedirect('http://b.pms.test/login');
        $this->assertNull($this->ctx()->run($this->b['tenant'], fn () => Reservation::find($this->b['reservation']->id)));
        $this->assertGreaterThan(5, $this->ctx()->run($this->b['tenant'], fn () => Reservation::count()));
        // Con Inertia, la navegación sale de la aplicación (otro subdominio).
        $this->post($this->url('/settings/demo/hotel'), [], ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', 'http://b.pms.test/login');

        $this->post($this->url('/settings/demo/otra'))->assertNotFound();
    }

    public function test_el_hotel_demo_tiene_6_plantas_de_12_habitaciones(): void
    {
        $units = collect(DemoSpaces::hotelTypes())->flatMap(fn ($t) => $t[3])->sort()->values();
        $this->assertCount(72, $units);
        $this->assertSame(72, $units->unique()->count());
        // Planta + habitación: la 605 es la quinta de la sexta planta.
        $this->assertSame(['101', '112', '601', '605', '612'], [$units[0], $units[11], $units[60], $units[64], $units[71]]);
    }

    public function test_la_seccion_demo_solo_en_las_cuentas_de_demostracion(): void
    {
        $this->actingAs($this->a['user'])->get($this->url('/settings?tab=demo'))->assertOk()->assertInertia(fn ($p) => $p->where('demo', true));
        $this->actingAs($this->b['user'])->get($this->url('/settings?tab=demo', 'b'))->assertInertia(fn ($p) => $p->where('demo', false));
    }
}
