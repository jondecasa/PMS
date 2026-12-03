<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Billing\Payments\PaymentGateway;
use App\Modules\Billing\PriceList;
use App\Modules\Billing\StoredPriceList;
use App\Modules\Billing\SubscriptionBilling;
use App\Modules\Billing\UsageMeter;
use App\Modules\Billing\UsageSnapshot;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeGateway;
use Tests\TestCase;

/** Sección Plataforma: la cuenta de Kaku gestiona a sus clientes, sus cobros y las tarifas. */
class PlatformTest extends TestCase
{
    private Tenant $platform;
    private User $admin;
    private array $a;
    private DirectoryTenant $entry;
    private FakeGateway $gw;

    protected function setUp(): void
    {
        parent::setUp();
        Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        $this->platform = $this->makePlatform();
        DirectoryTenant::create(['id' => $this->platform->id, 'slug' => 'plataforma', 'name' => 'Kaku', 'cell_id' => config('cells.id'), 'price_list' => '2026-12-v2']);
        $this->admin = $this->ctx()->run($this->platform, fn () => User::create([
            'name' => 'Administración', 'email' => 'admin@kaku.test', 'password' => 'secret-pass', 'role' => 'propietario', 'all_properties' => true,
        ]));

        $this->a = $this->makeTenantWithData('a'); // 2 unidades
        $this->entry = DirectoryTenant::create([
            'id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'Hotel A', 'cell_id' => config('cells.id'), 'price_list' => '2026-12',
            'stripe_customer_id' => 'cus_test_a', 'payment_method' => 'Visa ···4242', 'billing_status' => 'active',
        ]);
        $this->gw = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gw);
    }

    private function url(string $path, string $slug = 'plataforma'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    public function test_solo_los_administradores_de_la_cuenta_de_kaku_entran(): void
    {
        // El propietario de un hotel no ve la sección (ni en su cuenta ni en ninguna).
        $this->actingAs($this->a['user'])->get($this->url('/plataforma', 'a'))->assertForbidden();
        $this->get($this->url('/configuracion', 'a'))->assertInertia(fn (Assert $p) => $p->where('auth.is_platform', false));

        // Un usuario de la plataforma que no es administrador, tampoco.
        $staff = $this->ctx()->run($this->platform, fn () => User::create([
            'name' => 'Soporte', 'email' => 'soporte@kaku.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true,
        ]));
        $this->actingAs($staff)->get($this->url('/plataforma'))->assertForbidden();

        $this->actingAs($this->admin)->get($this->url('/plataforma'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Platform/Index')->where('auth.is_platform', true));
    }

    public function test_resumen_y_lista_de_clientes_sin_la_propia_plataforma(): void
    {
        app(UsageMeter::class)->snapshot($this->a['tenant'], '2026-12'); // 19 + 2 × 6 = 31
        app(SubscriptionBilling::class)->charge($this->entry, '2026-12');

        $this->actingAs($this->admin)->get($this->url('/plataforma'))
            ->assertInertia(fn (Assert $p) => $p
                ->has('clients', 1)
                ->where('clients.0.slug', 'a')
                ->where('clients.0.units', 2)
                ->where('clients.0.monthly', '31.00')
                ->where('clients.0.last_charge.status', 'paid')
                ->where('summary.clients', 1)
                ->where('summary.units', 2)
                ->where('summary.mrr', '31.00')
                ->where('summary.failed_charges', 0));

        $this->get($this->url("/plataforma/clientes/{$this->entry->id}"))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Platform/Client')
                ->where('client.usage.units', 2)
                ->where('client.charges.0.status', 'paid')
                ->where('client.charges.0.invoice_number', 'F'.now()->year.'-000001')
                ->where('client.snapshots.0.period', '2026-12'));

        // La propia plataforma no es un cliente.
        $this->get($this->url("/plataforma/clientes/{$this->platform->id}"))->assertNotFound();
    }

    public function test_suspender_cierra_la_cuenta_y_deja_de_facturarla(): void
    {
        $this->actingAs($this->admin)->put($this->url("/plataforma/clientes/{$this->entry->id}/estado"), ['status' => 'suspended'])
            ->assertSessionHas('success', 'Cuenta suspendida.');

        $this->assertSame('suspended', $this->entry->fresh()->status);
        $this->assertSame('suspended', Tenant::find($this->a['tenant']->id)->status);

        $this->actingAs($this->a['user'])->get($this->url('/hoy', 'a'))->assertForbidden()->assertSee('Cuenta suspendida');
        $this->artisan('billing:snapshot', ['--period' => '2027-01'])->assertSuccessful();
        $this->assertFalse(UsageSnapshot::where('tenant_id', $this->entry->id)->exists());

        $this->actingAs($this->admin)->put($this->url("/plataforma/clientes/{$this->entry->id}/estado"), ['status' => 'active']);
        $this->actingAs($this->a['user'])->get($this->url('/hoy', 'a'))->assertOk();
    }

    public function test_cambiar_la_tarifa_de_un_cliente(): void
    {
        $this->actingAs($this->admin)->put($this->url("/plataforma/clientes/{$this->entry->id}/tarifa"), ['price_list' => '2026-12-v2', 'billing_cycle' => 'annual'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-12-v2', $this->entry->fresh()->price_list);
        $this->assertSame('annual', $this->entry->fresh()->billing_cycle);

        $this->put($this->url("/plataforma/clientes/{$this->entry->id}/tarifa"), ['price_list' => 'no-existe', 'billing_cycle' => 'monthly'])
            ->assertSessionHasErrors('price_list');
    }

    public function test_reintentar_un_cobro_fallido(): void
    {
        app(UsageMeter::class)->snapshot($this->a['tenant'], '2026-12');
        $this->gw->nextStatus = 'failed';
        $charge = app(SubscriptionBilling::class)->charge($this->entry, '2026-12');
        $this->assertSame('failed', $charge->status);

        $this->gw->nextStatus = 'paid';
        $this->actingAs($this->admin)->post($this->url("/plataforma/cobros/{$charge->id}/reintentar"))
            ->assertSessionHas('success', 'Cobro realizado.');
        $this->assertSame('paid', $charge->fresh()->status);

        // Uno pagado ya no se reintenta.
        $this->post($this->url("/plataforma/cobros/{$charge->id}/reintentar"))->assertSessionHas('error', 'Este cobro no se puede reintentar.');
    }

    public function test_alta_de_cliente_con_su_propietario(): void
    {
        $this->actingAs($this->admin)->post($this->url('/plataforma/clientes'), [
            'name' => 'Hostal Nuevo', 'slug' => 'hostal-nuevo', 'owner_name' => 'Ane', 'owner_email' => 'Ane@Hostal.test',
        ])->assertRedirect()->assertSessionHas('credentials.email', 'ane@hostal.test');

        $entry = DirectoryTenant::where('slug', 'hostal-nuevo')->firstOrFail();
        $this->assertSame(PriceList::currentVersion(), $entry->price_list);
        $password = session('credentials.password');
        $owner = $this->ctx()->run(Tenant::findOrFail($entry->id), fn () => User::where('email', 'ane@hostal.test')->firstOrFail());
        $this->assertTrue(Hash::check($password, $owner->password));
        $this->assertTrue($owner->isAdmin());

        // Subdominio repetido o no válido.
        $this->post($this->url('/plataforma/clientes'), ['name' => 'Otro', 'slug' => 'hostal-nuevo', 'owner_name' => 'X', 'owner_email' => 'x@x.test'])->assertSessionHasErrors('slug');
        $this->post($this->url('/plataforma/clientes'), ['name' => 'Otro', 'slug' => 'Con Espacios', 'owner_name' => 'X', 'owner_email' => 'x@x.test'])->assertSessionHasErrors('slug');
    }

    public function test_tarifas_crear_hacer_vigente_y_borrar(): void
    {
        $this->actingAs($this->admin)->get($this->url('/plataforma/tarifas'))
            ->assertInertia(fn (Assert $p) => $p->component('Platform/PriceLists')
                ->where('price_lists.0.version', '2026-12-v2')
                ->where('price_lists.0.is_current', true));

        $base = ['name' => 'Tarifa marzo 2027', 'base_fee' => '89', 'floor_per_unit' => '4', 'annual_discount' => '20', 'vat_rate' => '21'];

        // Escala que baja del suelo: no se guarda.
        $this->post($this->url('/plataforma/tarifas'), $base + ['version' => 'mala', 'mode' => 'linear', 'linear' => ['first' => '9', 'last' => '3', 'until_unit' => 30]])
            ->assertSessionHasErrors('scale');
        $this->assertNull(StoredPriceList::find('mala'));

        $this->post($this->url('/plataforma/tarifas'), $base + ['version' => '2027-03', 'mode' => 'linear', 'linear' => ['first' => '9', 'last' => '4', 'until_unit' => 30]])
            ->assertSessionHasNoErrors();
        $this->post($this->url('/plataforma/tarifas'), $base + ['version' => '2027-04', 'mode' => 'tiers', 'tiers' => [['up_to' => 10, 'price' => '6'], ['up_to' => null, 'price' => '4.5']]])
            ->assertSessionHasNoErrors();
        $this->assertSame([[10, '6.00'], [null, '4.50']], StoredPriceList::find('2027-04')->tiers);
        $this->assertSame('0.2000', (string) StoredPriceList::find('2027-03')->annual_discount);

        // Aún no es vigente: los nuevos siguen con la anterior.
        $this->assertSame('2026-12-v2', PriceList::currentVersion());
        $this->put($this->url('/plataforma/tarifas/2027-03/vigente'))->assertSessionHasNoErrors();
        $this->assertSame('2027-03', PriceList::currentVersion());
        $this->assertSame('2027-03', app(TenantProvisioner::class)->provision('Hotel de marzo')->price_list);
        $this->assertSame('98.00', PriceList::current()->quote(1)->monthly); // 89 + 9
        $this->assertSame('2026-12', $this->entry->fresh()->price_list); // el cliente conserva la suya

        // Borrar: no la vigente, ni una con clientes; sí una sin usar.
        $this->delete($this->url('/plataforma/tarifas/2027-03'))->assertSessionHas('error', 'No se puede borrar la tarifa vigente.');
        $this->delete($this->url('/plataforma/tarifas/2026-12'))->assertSessionHas('error');
        $this->delete($this->url('/plataforma/tarifas/2027-04'))->assertSessionHas('success');
        $this->assertNull(StoredPriceList::find('2027-04'));
    }
}
