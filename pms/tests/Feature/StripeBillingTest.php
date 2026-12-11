<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Models\User;
use App\Modules\Billing\Payments\PaymentGateway;
use App\Modules\Billing\SubscriptionBilling;
use App\Modules\Billing\SubscriptionCharge;
use App\Modules\Billing\UsageMeter;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeGateway;
use Tests\TestCase;

/** Cobro de la suscripción con Stripe: método de pago, cobro mensual, impagos y webhooks. */
class StripeBillingTest extends TestCase
{
    private array $a;
    private DirectoryTenant $entry;
    private FakeGateway $gw;
    private const SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        $this->makePlatform(); // emisora de las facturas de suscripción
        $this->a = $this->makeTenantWithData('a'); // 2 unidades
        $this->entry = DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'Hotel A', 'cell_id' => config('cells.id'), 'price_list' => '2026-12-v2']);
        $this->gw = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gw);
        config(['services.stripe.webhook_secret' => self::SECRET]);
        app(UsageMeter::class)->snapshot($this->a['tenant'], '2026-12');
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function withPaymentMethod(): void
    {
        $this->entry->forceFill(['stripe_customer_id' => 'cus_test_a', 'payment_method' => 'Visa ···4242', 'billing_status' => 'active', 'billing_email' => 'pagos@a.test'])->save();
    }

    /** Firma como Stripe: t=…,v1=HMAC-SHA256(secreto, "t.payload"). */
    private function webhook(array $event, ?string $secret = null)
    {
        $payload = json_encode($event);
        $t = time();
        $sig = hash_hmac('sha256', "{$t}.{$payload}", $secret ?? self::SECRET);

        return $this->call('POST', '/directory/webhooks/stripe', [], [], [], ['HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}", 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    public function test_el_propietario_anade_su_metodo_de_pago(): void
    {
        $this->actingAs($this->a['user'])->post($this->url('/configuracion/suscripcion/metodo-pago'))
            ->assertRedirect('https://checkout.stripe.test/c/pay/cs_test_123');

        $this->get($this->url('/configuracion/suscripcion/metodo-pago/ok?session_id=cs_test_123'))->assertSessionHas('success');

        $e = $this->entry->fresh();
        $this->assertSame('Visa ···4242', $e->payment_method);
        $this->assertSame('active', $e->billing_status);
        $this->assertNotNull($e->stripe_customer_id);
        $this->assertSame('recepcion@a.test', $e->billing_email);

        // Cambiar de método no crea otro cliente en Stripe.
        $this->post($this->url('/configuracion/suscripcion/metodo-pago'));
        $this->assertSame(1, $this->gw->count('createCustomer'));
    }

    public function test_solo_el_propietario_gestiona_el_pago(): void
    {
        $staff = $this->ctx()->run($this->a['tenant'], fn () => User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'gerente', 'all_properties' => true]));

        $this->actingAs($staff)->post($this->url('/configuracion/suscripcion/metodo-pago'))->assertForbidden();
    }

    public function test_cobra_el_mes_con_la_tarifa_del_cliente_y_el_iva(): void
    {
        $this->withPaymentMethod();

        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();

        // 99 + 7,50 + 7,44 = 113,94 + 21 % IVA
        $this->assertSame('113.94', $c->net);
        $this->assertSame('23.93', $c->vat);
        $this->assertSame('137.87', $c->total);
        $this->assertSame('paid', $c->status);
        $this->assertNotNull($c->paid_at);

        [, $args] = $this->gw->calls[array_key_last($this->gw->calls)];
        [$customer, $lines] = $args;
        $this->assertSame('cus_test_a', $customer);
        // Stripe cobra exactamente la factura legal: bases + línea de IVA.
        $this->assertSame(13787, array_sum(array_column($lines, 'amount_cents')));
        $this->assertSame(['description' => 'IVA 21 %', 'amount_cents' => 2393], end($lines));
        $this->assertSame('Cuota fija mensual', $lines[0]['description']);
        $this->assertStringContainsString('Habitaciones 1–2 (escalado de 7,50 € a 7,44 €)', $lines[1]['description']);
    }

    public function test_nunca_cobra_dos_veces_el_mismo_mes(): void
    {
        $this->withPaymentMethod();
        $billing = app(SubscriptionBilling::class);

        $billing->charge($this->entry, '2026-12');
        $billing->charge($this->entry, '2026-12');
        $this->artisan('billing:charge', ['--period' => '2026-12'])->assertSuccessful();

        $this->assertSame(1, $this->gw->count('chargeInvoice'));
        $this->assertSame(1, SubscriptionCharge::count());
    }

    public function test_sin_metodo_de_pago_no_se_intenta_cobrar(): void
    {
        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();

        $this->assertSame('pending', $c->status);
        $this->assertSame('Sin método de pago.', $c->failure_message);
        $this->assertSame(0, $this->gw->count('chargeInvoice'));
    }

    public function test_un_impago_avisa_al_propietario_y_se_reintenta_al_cambiar_la_tarjeta(): void
    {
        $this->withPaymentMethod();
        $this->gw->nextStatus = 'failed';
        $first = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();

        $this->assertSame('failed', $first->status);
        $this->assertSame('past_due', $this->entry->fresh()->billing_status);
        $this->assertSame(today()->toDateString(), $this->entry->fresh()->past_due_since->toDateString());
        $this->actingAs($this->a['user'])->get($this->url('/hoy'))->assertInertia(fn (Assert $p) => $p->where('billing_alert.blocked', false)
            ->where('billing_alert.blocks_at', today()->addMonthNoOverflow()->toDateString())->where('billing_alert.can_fix', true));

        // Nueva tarjeta: se reintenta sobre la MISMA factura de Stripe.
        $this->gw->nextStatus = 'paid';
        $this->gw->customerForSession = 'cus_test_a';
        $this->get($this->url('/configuracion/suscripcion/metodo-pago/ok?session_id=cs_test_456'));

        $c = SubscriptionCharge::first();
        $this->assertSame('paid', $c->status);
        $this->assertSame($first->stripe_invoice_id, $c->stripe_invoice_id);
        $this->assertSame(1, $this->gw->count('retryInvoice'));
        $this->assertSame('active', $this->entry->fresh()->billing_status);
        $this->assertNull($this->entry->fresh()->past_due_since);
    }

    public function test_el_webhook_rechaza_firmas_falsas_y_sin_configurar(): void
    {
        $this->webhook(['id' => 'evt_1', 'type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_x']]], 'whsec_otro')->assertStatus(400);

        config(['services.stripe.webhook_secret' => null]);
        $this->webhook(['id' => 'evt_1', 'type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_x']]])->assertStatus(503);
    }

    public function test_webhook_de_impago_y_de_pago_posterior_e_idempotencia(): void
    {
        $this->withPaymentMethod();
        $this->gw->nextStatus = 'open'; // p. ej. SEPA: se confirma después
        $c = app(SubscriptionBilling::class)->charge($this->entry, '2026-12')->sole();
        $this->assertSame('open', $c->status);

        $failed = ['id' => 'evt_fail', 'type' => 'invoice.payment_failed', 'data' => ['object' => [
            'id' => $c->stripe_invoice_id, 'object' => 'invoice', 'hosted_invoice_url' => 'https://invoice.stripe.test/i/1',
            'last_finalization_error' => ['message' => 'Saldo insuficiente'],
        ]]];
        $this->webhook($failed)->assertOk()->assertJsonPath('duplicate', false);
        $this->assertSame('failed', $c->fresh()->status);
        $this->assertSame('Saldo insuficiente', $c->fresh()->failure_message);
        $this->assertSame('past_due', $this->entry->fresh()->billing_status);

        $this->webhook($failed)->assertOk()->assertJsonPath('duplicate', true); // reenvío de Stripe: se ignora

        $this->webhook(['id' => 'evt_paid', 'type' => 'invoice.paid', 'data' => ['object' => ['id' => $c->stripe_invoice_id, 'object' => 'invoice']]])->assertOk();
        $this->assertSame('paid', $c->fresh()->status);
        $this->assertSame('active', $this->entry->fresh()->billing_status);

        // Un evento atrasado de fallo no deshace el pago.
        $this->webhook(['id' => 'evt_late', 'type' => 'invoice.payment_failed', 'data' => ['object' => ['id' => $c->stripe_invoice_id, 'object' => 'invoice']]])->assertOk();
        $this->assertSame('paid', $c->fresh()->status);
    }

    public function test_el_propietario_ve_metodo_de_pago_y_recibos(): void
    {
        $this->withPaymentMethod();
        app(SubscriptionBilling::class)->charge($this->entry, '2026-12');

        $this->actingAs($this->a['user'])->get($this->url('/configuracion'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('subscription.billing.payment_method', 'Visa ···4242')
                ->where('subscription.billing.status', 'active')
                ->where('subscription.billing.charges.0.total', '137.87')
                ->where('subscription.billing.charges.0.status_label', 'Pagada'));
    }
}
