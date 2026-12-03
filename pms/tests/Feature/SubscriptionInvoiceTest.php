<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Modules\Billing\Payments\PaymentGateway;
use App\Modules\Billing\SubscriptionBilling;
use App\Modules\Billing\SubscriptionCharge;
use App\Modules\Billing\UsageMeter;
use App\Modules\Billing\UsageSnapshot;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\Verifactu\Chain;
use App\Modules\Properties\Models\LegalEntity;
use App\Tenancy\Models\Tenant;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Fakes\FakeGateway;
use Tests\TestCase;

/** Factura legal (Verifactu) de la suscripción, emitida por la empresa del PMS antes de cobrar. */
class SubscriptionInvoiceTest extends TestCase
{
    private Tenant $platform;
    private array $a;
    private DirectoryTenant $entry;
    private FakeGateway $gw;

    protected function setUp(): void
    {
        parent::setUp();
        Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        $this->platform = $this->makePlatform();
        $this->a = $this->makeTenantWithData('a');
        $this->entry = DirectoryTenant::create([
            'id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'Hotel A', 'cell_id' => config('cells.id'), 'price_list' => '2026-12-v2',
            'stripe_customer_id' => 'cus_test_a', 'payment_method' => 'Visa ···4242', 'billing_status' => 'active',
        ]);
        $this->gw = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gw);
        app(UsageMeter::class)->snapshot($this->a['tenant'], '2026-12');
    }

    private function inPlatform(callable $fn): mixed
    {
        return $this->ctx()->run($this->platform, $fn);
    }

    public function test_se_emite_factura_completa_antes_de_cobrar_y_stripe_cobra_lo_facturado(): void
    {
        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();

        $this->assertSame('F'.now()->year.'-000001', $c->invoice_number);
        $this->assertSame('paid', $c->status);

        $this->inPlatform(function () use ($c) {
            $inv = Invoice::with('lines', 'legalEntity')->findOrFail($c->platform_invoice_id);
            $customerEntity = $this->ctx()->run($this->a['tenant'], fn () => LegalEntity::first());

            $this->assertSame('F1', $inv->type);
            $this->assertSame('Kaku Software SL', $inv->legalEntity->name);    // emisor: la empresa del PMS
            $this->assertSame($customerEntity->tax_id, $inv->customer_tax_id); // receptor: el cliente
            $this->assertSame('113.94', $inv->base_total);                    // 99 + 7,50 + 7,44 (tarifa sin IVA)
            $this->assertSame('23.93', $inv->vat_total);
            $this->assertSame('137.87', $inv->total);
            $this->assertSame([['rate' => '21.00', 'base' => '113.94', 'vat' => '23.93']], $inv->vatBreakdown());
            $this->assertSame(1, VerifactuRecord::where('invoice_id', $inv->id)->value('sequence'));
            $this->assertSame([], app(Chain::class)->verify($inv->legalEntity));
        });

        // Lo que se cobra en Stripe coincide al céntimo con la factura.
        [, [, $lines]] = $this->gw->calls[array_key_last($this->gw->calls)];
        $this->assertSame(13787, array_sum(array_column($lines, 'amount_cents')));
        $this->assertSame('137.87', $c->total);
    }

    public function test_repetir_el_cobro_no_emite_otra_factura(): void
    {
        $billing = app(SubscriptionBilling::class);
        $this->gw->nextStatus = 'failed';
        $billing->charge($this->entry, '2026-12');
        $this->gw->nextStatus = 'paid';
        $billing->charge($this->entry, '2026-12'); // reintento

        $this->assertSame(1, $this->inPlatform(fn () => Invoice::count()));
    }

    public function test_sin_metodo_de_pago_tambien_se_factura_pero_no_se_cobra(): void
    {
        $this->entry->forceFill(['payment_method' => null])->save();

        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();

        $this->assertNotNull($c->invoice_number);
        $this->assertSame('pending', $c->status);
        $this->assertSame(0, $this->gw->count('chargeInvoice'));
    }

    public function test_sin_nif_simplificada_hasta_400_y_por_encima_no_se_factura_ni_cobra(): void
    {
        $this->ctx()->run($this->a['tenant'], fn () => LegalEntity::query()->first()->update(['tax_id' => null]));

        $small = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole(); // 137,87 €
        $this->assertSame('S'.now()->year.'-000001', $small->invoice_number);

        // Un cliente grande sin NIF: 200 unidades → más de 400 €.
        UsageSnapshot::where('tenant_id', $this->entry->id)->update(['period' => '2026-11', 'billable_units' => 200]);
        $big = app(SubscriptionBilling::class)->charge($this->entry, '2026-11')->sole();
        $this->assertNull($big->invoice_number);
        $this->assertSame('pending', $big->status);
        $this->assertStringContainsString('faltan los datos fiscales', $big->failure_message);
        $this->assertSame(1, $this->gw->count('chargeInvoice'));
    }

    public function test_el_propietario_cambia_sus_datos_de_facturacion(): void
    {
        $this->actingAs($this->a['user'])
            ->put('http://a.pms.test/configuracion/suscripcion/datos', ['billing_name' => 'Hoteles A SL', 'billing_tax_id' => 'b12345678', 'billing_address' => 'Calle Mayor 1, Madrid'])
            ->assertSessionHasNoErrors();

        $c = app(SubscriptionBilling::class)->charge($this->entry->fresh(), '2026-12')->sole();
        $this->inPlatform(function () use ($c) {
            $inv = Invoice::find($c->platform_invoice_id);
            $this->assertSame('Hoteles A SL', $inv->customer_name);
            $this->assertSame('B12345678', $inv->customer_tax_id);
        });
    }

    public function test_el_cliente_ve_su_factura_solo_lectura_y_nadie_mas(): void
    {
        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();
        $url = "/configuracion/suscripcion/facturas/{$c->id}";

        $this->actingAs($this->a['user'])->get("http://a.pms.test{$url}")
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('InvoiceView')
                ->where('invoice.number', $c->invoice_number)
                ->where('readonly', true)
                ->where('invoice.records', [])
                ->where('invoice.entity.name', 'Kaku Software SL'));

        // No aparece entre las facturas que el cliente emite a sus huéspedes.
        $this->get('http://a.pms.test/facturas')->assertInertia(fn (Assert $p) => $p->has('invoices', 0));

        // Otro cliente no puede verla ni adivinando el número de cobro.
        $b = $this->makeTenantWithData('b');
        $this->actingAs($b['user'])->get("http://b.pms.test{$url}")->assertNotFound();
    }

    public function test_la_plataforma_puede_abonar_una_factura_de_suscripcion_al_centimo(): void
    {
        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();

        $this->inPlatform(function () use ($c) {
            $orig = Invoice::findOrFail($c->platform_invoice_id);
            $rect = app(Invoicing::class)->rectify($orig, 'Abono por incidencia del servicio', null);

            $this->assertSame('-113.94', $rect->base_total);
            $this->assertSame('-23.93', $rect->vat_total);
            $this->assertSame('-137.87', $rect->total);
        });
    }

    public function test_sin_empresa_emisora_configurada_no_se_cobra(): void
    {
        config(['billing.issuer.tenant' => 'no-existe']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('platform:setup');
        app(SubscriptionBilling::class)->charge($this->entry, '2026-12');
    }

    public function test_la_empresa_emisora_no_se_cobra_a_si_misma(): void
    {
        DirectoryTenant::create(['id' => $this->platform->id, 'slug' => $this->platform->slug, 'name' => 'PMS', 'cell_id' => config('cells.id'), 'price_list' => '2026-12-v2']);

        $this->artisan('billing:snapshot', ['--period' => '2027-01'])->assertSuccessful();

        $this->assertFalse(UsageSnapshot::where('tenant_id', $this->platform->id)->exists());
        $this->assertTrue(UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->where('period', '2027-01')->exists());
    }
}
