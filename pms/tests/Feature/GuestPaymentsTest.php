<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Providers\RedsysProvider;
use App\Modules\Payments\Providers\RedsysSignature as S;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Cobros con tarjeta a huéspedes: Redsys y Stripe Connect, en la cuenta de cada sociedad. */
class GuestPaymentsTest extends TestCase
{
    private const KEY = RedsysProvider::TEST_CREDENTIALS['secret'];
    private array $a;
    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        // Como en producción, el cliente existe en el directorio (para enrutar los webhooks de Connect).
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $this->r = $this->ctx()->run($this->a['tenant'], fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => today()->toDateString(), 'departure' => today()->addDays(2)->toDateString(),
            'holder_name' => 'Lucía Martín', 'holder_email' => 'lucia@ejemplo.test',
        ]));
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function redsys(): void
    {
        $this->actingAs($this->a['user'])->put($this->url("/configuracion/cobros/{$this->a['property']->legal_entity_id}/redsys"), ['use_test' => true])
            ->assertSessionHasNoErrors();
    }

    /** Crea un enlace como recepción y devuelve [pago, token]. */
    private function link(string $amount, string $kind = 'charge'): array
    {
        $this->actingAs($this->a['user'])->post($this->url("/reservas/{$this->r->id}/cobros-tarjeta"), ['amount' => $amount, 'kind' => $kind])
            ->assertSessionHas('payment_link');
        $token = basename(session('payment_link'));

        // Por el token, no "el último": dos cobros pueden crearse en el mismo segundo.
        return [$this->as(fn () => GuestPayment::where('token_hash', hash('sha256', $token))->firstOrFail()), $token];
    }

    /** Notificación de Redsys firmada como la envía Redsys. */
    private function notify(string $token, GuestPayment $p, array $over = [], ?string $key = null)
    {
        $params = S::encodeParams($over + ['Ds_Order' => $p->order, 'Ds_Amount' => (string) RedsysProvider::cents($p->amount), 'Ds_Response' => '0000', 'Ds_AuthorisationCode' => '123456']);

        return $this->post($this->url("/pago/{$token}/notificacion"), [
            'Ds_SignatureVersion' => S::VERSION, 'Ds_MerchantParameters' => $params,
            'Ds_Signature' => strtr(S::sign($params, $p->order, $key ?? self::KEY), '+/', '-_'),
        ]);
    }

    /** Respuesta REST de Redsys firmada. */
    private function fakeRedsysRest(string $order, string $code): void
    {
        $params = S::encodeParams(['Ds_Order' => $order, 'Ds_Response' => $code]);
        Http::fake(['sis-t.redsys.es:25443/*' => Http::response(['Ds_SignatureVersion' => S::VERSION, 'Ds_MerchantParameters' => $params, 'Ds_Signature' => S::sign($params, $order, self::KEY)])]);
    }

    private function paid(): string
    {
        return (string) $this->as(fn () => $this->r->fresh()->paid);
    }

    public function test_la_clave_de_redsys_se_guarda_cifrada(): void
    {
        $this->redsys();

        $raw = $this->as(fn () => DB::table('payment_accounts')->value('redsys_secret'));
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertSame(self::KEY, $this->as(fn () => PaymentAccount::first()->redsys_secret));

        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $p) => $p
            ->where('payment_accounts.0.account.provider', 'redsys')
            ->where('payment_accounts.0.account.has_secret', true)
            ->missing('payment_accounts.0.account.redsys_secret'));
    }

    public function test_redsys_pago_con_notificacion_firmada_se_apunta_una_sola_vez(): void
    {
        $this->redsys();
        [$p, $token] = $this->link('100.00');

        // La página del huésped lleva el formulario firmado hacia el entorno de pruebas de Redsys.
        $this->get($this->url("/pago/{$token}"))->assertInertia(fn (Assert $page) => $page->component('GuestPay')
            ->where('redsys_form.action', RedsysProvider::ENDPOINTS['test']['redirect'])
            ->where('payment.amount', '100.00')
            ->missing('payment.order'));

        $this->notify($token, $p)->assertOk()->assertSee('OK');
        $this->notify($token, $p)->assertOk();                         // reintento de Redsys
        $this->get($this->url("/pago/{$token}/ok"))->assertOk();       // vuelta del navegador

        $this->as(fn () => $this->assertSame('paid', $p->fresh()->status));
        $this->assertSame('100.00', $this->paid()); // una sola vez en la ficha
    }

    public function test_redsys_rechaza_notificaciones_manipuladas(): void
    {
        $this->redsys();
        [$p, $token] = $this->link('100.00');

        $this->notify($token, $p, ['Ds_Amount' => '1'])->assertStatus(400);                        // importe cambiado
        $this->notify($token, $p, [], base64_encode(str_repeat('k', 24)))->assertStatus(400);        // firma con otra clave
        $this->notify($token, $p, ['Ds_Order' => '2601019ZZZZZ'])->assertStatus(400);               // otro pedido

        $this->as(fn () => $this->assertSame('pending', $p->fresh()->status));
        $this->assertSame('0.00', $this->paid());
    }

    public function test_redsys_pago_denegado(): void
    {
        $this->redsys();
        [$p, $token] = $this->link('50.00');

        $this->notify($token, $p, ['Ds_Response' => '0190'])->assertOk();

        $this->as(fn () => $this->assertSame('failed', $p->fresh()->status));
        $this->assertSame('0.00', $this->paid());
    }

    public function test_redsys_fianza_se_retiene_cobra_en_parte_y_otra_se_libera(): void
    {
        $this->redsys();
        [$p, $token] = $this->link('150.00', 'preauth');
        $this->notify($token, $p)->assertOk();
        $this->as(fn () => $this->assertSame('authorized', $p->fresh()->status));
        $this->assertSame('0.00', $this->paid()); // retener no es cobrar

        $this->fakeRedsysRest($p->order, '0900');
        $this->post($this->url("/cobros-tarjeta/{$p->id}/capturar"), ['amount' => '40'])->assertSessionHas('success');
        $this->assertSame('40.00', $this->paid());
        Http::assertSent(fn ($req) => S::decode($req['Ds_MerchantParameters'])['DS_MERCHANT_TRANSACTIONTYPE'] === '2');

        [$p2, $token2] = $this->link('80.00', 'preauth');
        $this->notify($token2, $p2)->assertOk();
        $this->fakeRedsysRest($p2->order, '0400');
        $this->post($this->url("/cobros-tarjeta/{$p2->id}/liberar"))->assertSessionHas('success');
        $this->as(fn () => $this->assertSame('released', $p2->fresh()->status));
        $this->assertSame('40.00', $this->paid());
    }

    public function test_solo_propietario_y_gerente_devuelven_y_nunca_mas_de_lo_cobrado(): void
    {
        $this->redsys();
        [$p, $token] = $this->link('100.00');
        $this->notify($token, $p);
        $staff = $this->as(fn () => User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));

        $this->actingAs($staff)->post($this->url("/cobros-tarjeta/{$p->id}/devolver"), ['amount' => '10'])->assertForbidden();

        $this->fakeRedsysRest($p->order, '0900');
        $this->actingAs($this->a['user'])->post($this->url("/cobros-tarjeta/{$p->id}/devolver"), ['amount' => '30'])->assertSessionHas('success');
        $this->assertSame('70.00', $this->paid());
        $this->post($this->url("/cobros-tarjeta/{$p->id}/devolver"), ['amount' => '80'])->assertSessionHas('error'); // solo quedan 70
        $this->assertSame('70.00', $this->paid());
    }

    public function test_stripe_connect_alta_y_pago_simulados(): void
    {
        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/configuracion/cobros/{$entity}/stripe"))
            ->assertRedirect($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"))->assertSessionHas('success');

        $acct = $this->as(fn () => PaymentAccount::first());
        $this->assertSame(['stripe', 'active'], [$acct->provider, $acct->status]);
        $this->assertSame($this->a['tenant']->id, DB::connection('directory')->table('connected_accounts')->where('stripe_account_id', $acct->stripe_account_id)->value('tenant_id'));

        [$p, $token] = $this->link('120.00');
        $this->post($this->url("/pago/{$token}/iniciar"))->assertRedirect($this->url("/pago/{$token}/simulado"));
        $this->get($this->url("/pago/{$token}/simulado"))->assertOk()->assertInertia(fn ($page) => $page->component('GuestPay')->where('simulated', true));
        $this->post($this->url("/pago/{$token}/simulado"), ['result' => 'ok'])->assertRedirect();

        $this->as(fn () => $this->assertSame('paid', $p->fresh()->status));
        $this->assertSame('120.00', $this->paid());
    }

    public function test_reglas_de_importe_y_sin_cuenta(): void
    {
        $this->actingAs($this->a['user'])->post($this->url("/reservas/{$this->r->id}/cobros-tarjeta"), ['amount' => '10', 'kind' => 'charge'])
            ->assertSessionHas('error'); // sin cuenta de cobro

        $this->redsys();
        $this->post($this->url("/reservas/{$this->r->id}/cobros-tarjeta"), ['amount' => '9999', 'kind' => 'charge'])
            ->assertSessionHas('error', 'El importe supera lo pendiente de la ficha.');
        $this->post($this->url("/reservas/{$this->r->id}/cobros-tarjeta"), ['amount' => '500', 'kind' => 'preauth'])
            ->assertSessionHas('payment_link'); // una fianza puede superar el saldo
    }

    public function test_el_enlace_no_sirve_en_otro_cliente_ni_caducado(): void
    {
        $this->redsys();
        [$p, $token] = $this->link('100.00');
        $this->makeTenantWithData('b');

        $this->get($this->url("/pago/{$token}", 'b'))->assertNotFound();
        $this->get($this->url('/pago/'.str_repeat('x', 48)))->assertNotFound();

        $this->as(fn () => $p->forceFill(['expires_at' => now()->subMinute()])->save());
        $this->get($this->url("/pago/{$token}"))->assertInertia(fn (Assert $page) => $page->where('payment.status', 'expired')->where('redsys_form', null));
    }

    public function test_webhook_de_stripe_connect_firmado_se_enruta_al_cliente(): void
    {
        config(['services.stripe.connect_webhook_secret' => 'whsec_connect']);
        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $acct = $this->as(fn () => tap(PaymentAccount::first(), fn ($a) => $a->forceFill(['status' => 'pending'])->save()));

        $payload = json_encode(['id' => 'evt_c1', 'type' => 'account.updated', 'account' => $acct->stripe_account_id, 'data' => ['object' => ['id' => $acct->stripe_account_id]]]);
        $t = time();
        $sig = fn ($secret) => "t={$t},v1=".hash_hmac('sha256', "{$t}.{$payload}", $secret);
        $send = fn ($s) => $this->call('POST', '/directory/webhooks/stripe-connect', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $s, 'CONTENT_TYPE' => 'application/json'], $payload);

        $send($sig('whsec_otro'))->assertStatus(400);
        $send($sig('whsec_connect'))->assertOk()->assertJsonPath('duplicate', false);
        $send($sig('whsec_connect'))->assertOk()->assertJsonPath('duplicate', true);

        $this->as(fn () => $this->assertSame('active', PaymentAccount::first()->status));
    }
}
