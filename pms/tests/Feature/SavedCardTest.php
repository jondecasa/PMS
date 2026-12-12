<?php

namespace Tests\Feature;

use App\Modules\Payments\Mail\SavedCardChargeMail;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\SavedCard;
use App\Modules\Payments\Providers\RedsysProvider;
use App\Modules\Payments\Providers\RedsysSignature as S;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Tarjeta guardada al pagar y cargos posteriores sin el huésped (Stripe off-session y Redsys MIT). */
class SavedCardTest extends TestCase
{
    private const KEY = RedsysProvider::TEST_CREDENTIALS['secret'];
    private array $a;
    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $this->r = $this->as(fn () => app(CreateReservation::class)->handle([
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

    private function stripe(): void
    {
        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/settings/payments/{$entity}/stripe"));
        $this->get($this->url("/settings/payments/{$entity}/stripe/return"))->assertSessionHas('success');
    }

    private function link(string $amount, bool $save = true, string $kind = 'charge'): array
    {
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$this->r->id}/card-payments"), ['amount' => $amount, 'kind' => $kind, 'save_card' => $save])
            ->assertSessionHas('payment_link');
        $token = basename(session('payment_link'));

        return [$this->as(fn () => GuestPayment::where('token_hash', hash('sha256', $token))->firstOrFail()), $token];
    }

    /** El huésped paga con Stripe (simulado) y deja la tarjeta guardada. */
    private function payWithStripe(string $amount = '50.00'): SavedCard
    {
        $this->stripe();
        [, $token] = $this->link($amount);
        $this->post($this->url("/pay/{$token}/simulated"), ['result' => 'ok'])->assertRedirect();

        return $this->as(fn () => SavedCard::firstOrFail());
    }

    private function paid(): string
    {
        return (string) $this->as(fn () => $this->r->fresh()->paid);
    }

    private function balance(): string
    {
        return $this->as(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->balance($this->r->fresh()));
    }

    public function test_el_huesped_acepta_guardar_la_tarjeta_y_despues_se_le_cobra_un_cargo(): void
    {
        $this->stripe();
        [$p, $token] = $this->link('50.00');

        // La página de pago le avisa antes de pagar.
        $this->get($this->url("/pay/{$token}"))->assertInertia(fn (Assert $page) => $page->component('GuestPay')
            ->where('payment.save_card', true)->where('merchant', fn ($m) => is_string($m) && $m !== ''));
        $this->post($this->url("/pay/{$token}/simulated"), ['result' => 'ok']);

        $card = $this->as(fn () => SavedCard::firstOrFail());
        $this->assertSame(['visa', '4242', $this->r->id, $p->id], [$card->brand, $card->last4, $card->reservation_id, $card->guest_payment_id]);
        $this->assertStringStartsWith('cus_sim_', $this->as(fn () => $card->fresh()->reference()['customer']));
        // La referencia en la pasarela va cifrada.
        $raw = $this->as(fn () => DB::table('saved_cards')->where('id', $card->id)->value('secret'));
        $this->assertNotEmpty($raw);
        $this->assertStringNotContainsString('cus_sim_', $raw);

        // Aparece en la ficha.
        $this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$this->r->id}"))->assertOk()
            ->assertJsonPath('saved_cards.0.label', 'Visa ···· 4242')->assertJsonPath('saved_cards.0.blocked', null);

        // Tras la salida aparece un consumo: se cobra con la tarjeta guardada.
        $before = $this->paid();
        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => '30.00'])
            ->assertSessionHas('success');
        $this->assertSame(bcadd($before, '30', 2), $this->paid());
        $charge = $this->as(fn () => GuestPayment::where('saved_card_id', $card->id)->firstOrFail());
        $this->assertSame(['paid', '30.00'], [$charge->status, (string) $charge->amount]);
        Mail::assertSent(SavedCardChargeMail::class, fn (SavedCardChargeMail $m) => $m->hasTo('lucia@ejemplo.test') && $m->card === 'Visa ···· 4242');

        // Y se puede devolver como cualquier cobro.
        $this->actingAs($this->a['user'])->post($this->url("/card-payments/{$charge->id}/refund"), ['amount' => '10.00'])->assertSessionHas('success');
        $this->assertSame(bcadd($before, '20', 2), $this->paid());
    }

    public function test_un_rechazo_queda_apuntado_y_no_suma_ni_avisa(): void
    {
        $card = $this->payWithStripe();
        $before = $this->paid();

        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => '20.13'])
            ->assertSessionHas('error', 'No se ha podido cobrar: Tarjeta rechazada (simulado).');
        $this->assertSame($before, $this->paid());
        $this->as(fn () => $this->assertSame('failed', GuestPayment::where('saved_card_id', $card->id)->value('status')));
        Mail::assertNotSent(SavedCardChargeMail::class);
    }

    public function test_limites_importe_tarjeta_borrada_y_plazo_tras_la_salida(): void
    {
        $card = $this->payWithStripe();

        // Como mucho lo pendiente de la ficha.
        $over = bcadd($this->balance(), '1', 2);
        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => $over])
            ->assertSessionHas('error', 'El importe supera lo pendiente de la ficha.');

        // Hasta 60 días después de la salida.
        $this->travelTo(today()->addDays(2 + 61));
        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => '10.00'])
            ->assertSessionHas('error', 'Han pasado más de 60 días desde la salida.');
        $this->travelBack();

        // Borrada: ya no se puede usar ni se muestra.
        $this->actingAs($this->a['user'])->delete($this->url("/saved-cards/{$card->id}"))->assertSessionHas('success');
        $this->as(fn () => $this->assertNotNull(DB::table('saved_cards')->where('id', $card->id)->value('revoked_at')));
        $this->assertNull($this->as(fn () => DB::table('saved_cards')->where('id', $card->id)->value('secret')));
        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => '10.00'])
            ->assertSessionHas('error', 'La tarjeta se borró.');
        $this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$this->r->id}"))->assertJsonCount(0, 'saved_cards');
        $this->as(fn () => $this->assertSame(0, GuestPayment::whereNotNull('saved_card_id')->count()));
    }

    public function test_sin_consentimiento_no_se_guarda_la_tarjeta(): void
    {
        $this->stripe();
        [, $token] = $this->link('50.00', save: false);
        $this->get($this->url("/pay/{$token}"))->assertInertia(fn (Assert $page) => $page->where('payment.save_card', false));
        $this->post($this->url("/pay/{$token}/simulated"), ['result' => 'ok']);

        $this->as(fn () => $this->assertSame(0, SavedCard::count()));
    }

    public function test_redsys_pide_el_token_cof_y_cobra_despues_como_mit(): void
    {
        $this->actingAs($this->a['user'])->put($this->url("/settings/payments/{$this->a['property']->legal_entity_id}/redsys"), ['use_test' => true])->assertSessionHasNoErrors();
        [$p, $token] = $this->link('50.00');

        // El formulario firmado pide a Redsys que guarde la tarjeta.
        $fields = null;
        $this->get($this->url("/pay/{$token}"))->assertInertia(function (Assert $page) use (&$fields) {
            $fields = $page->toArray()['props']['redsys_form']['fields'];
        });
        $params = S::decode($fields['Ds_MerchantParameters']);
        $this->assertSame(['REQUIRED', 'S', 'C'], [$params['DS_MERCHANT_IDENTIFIER'], $params['DS_MERCHANT_COF_INI'], $params['DS_MERCHANT_COF_TYPE']]);

        // Redsys notifica el pago con el token y los datos de la tarjeta.
        $notif = S::encodeParams(['Ds_Order' => $p->order, 'Ds_Amount' => '5000', 'Ds_Response' => '0000', 'Ds_AuthorisationCode' => '111111',
            'Ds_Merchant_Identifier' => 'tok-redsys-123', 'Ds_Merchant_Cof_Txnid' => 'txn-999', 'Ds_Card_Number' => '454881******0003', 'Ds_ExpiryDate' => '4912', 'Ds_Card_Brand' => '1']);
        $this->post($this->url("/pay/{$token}/notification"), ['Ds_SignatureVersion' => S::VERSION, 'Ds_MerchantParameters' => $notif, 'Ds_Signature' => S::sign($notif, $p->order, self::KEY)])->assertOk();

        $card = $this->as(fn () => SavedCard::firstOrFail());
        $this->assertSame(['visa', '0003', 12, 2049], [$card->brand, $card->last4, $card->exp_month, $card->exp_year]);

        // Cargo posterior por REST: token, id de la transacción inicial y exención MIT.
        Http::fake(['sis-t.redsys.es:25443/*' => function ($req) {
            $order = S::decode($req['Ds_MerchantParameters'])['DS_MERCHANT_ORDER'];
            $resp = S::encodeParams(['Ds_Order' => $order, 'Ds_Response' => '0000', 'Ds_AuthorisationCode' => '222222']);

            return Http::response(['Ds_SignatureVersion' => S::VERSION, 'Ds_MerchantParameters' => $resp, 'Ds_Signature' => S::sign($resp, $order, self::KEY)]);
        }]);
        $before = $this->paid();
        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => '25.00'])->assertSessionHas('success');

        Http::assertSent(function ($req) {
            $d = S::decode($req['Ds_MerchantParameters']);

            return $d['DS_MERCHANT_IDENTIFIER'] === 'tok-redsys-123' && $d['DS_MERCHANT_COF_TXNID'] === 'txn-999'
                && $d['DS_MERCHANT_EXCEP_SCA'] === 'MIT' && $d['DS_MERCHANT_COF_INI'] === 'N' && $d['DS_MERCHANT_AMOUNT'] === '2500';
        });
        $this->assertSame(bcadd($before, '25', 2), $this->paid());
        $this->as(fn () => $this->assertSame('222222', GuestPayment::where('saved_card_id', $card->id)->value('provider_ref')));
    }

    public function test_redsys_denegado_en_el_cargo_posterior(): void
    {
        $this->actingAs($this->a['user'])->put($this->url("/settings/payments/{$this->a['property']->legal_entity_id}/redsys"), ['use_test' => true]);
        [$p, $token] = $this->link('50.00');
        $notif = S::encodeParams(['Ds_Order' => $p->order, 'Ds_Amount' => '5000', 'Ds_Response' => '0000', 'Ds_Merchant_Identifier' => 'tok-1', 'Ds_Card_Number' => '4548********0003']);
        $this->post($this->url("/pay/{$token}/notification"), ['Ds_SignatureVersion' => S::VERSION, 'Ds_MerchantParameters' => $notif, 'Ds_Signature' => S::sign($notif, $p->order, self::KEY)]);
        $card = $this->as(fn () => SavedCard::firstOrFail());

        Http::fake(['sis-t.redsys.es:25443/*' => function ($req) {
            $order = S::decode($req['Ds_MerchantParameters'])['DS_MERCHANT_ORDER'];
            $resp = S::encodeParams(['Ds_Order' => $order, 'Ds_Response' => '0190']);

            return Http::response(['Ds_SignatureVersion' => S::VERSION, 'Ds_MerchantParameters' => $resp, 'Ds_Signature' => S::sign($resp, $order, self::KEY)]);
        }]);
        $this->actingAs($this->a['user'])->post($this->url("/saved-cards/{$card->id}/charge"), ['amount' => '25.00'])
            ->assertSessionHas('error', 'No se ha podido cobrar: Operación denegada por el banco (código 190).');
    }

    public function test_otro_cliente_no_puede_usar_la_tarjeta(): void
    {
        $card = $this->payWithStripe();
        $b = $this->makeTenantWithData('b');
        \App\Directory\Models\DirectoryTenant::create(['id' => $b['tenant']->id, 'slug' => 'b', 'name' => 'B', 'cell_id' => config('cells.id')]);

        $this->actingAs($b['user'])->post($this->url("/saved-cards/{$card->id}/charge", 'b'), ['amount' => '10.00'])->assertNotFound();
        $this->actingAs($b['user'])->delete($this->url("/saved-cards/{$card->id}", 'b'))->assertNotFound();
        $this->as(fn () => $this->assertSame(0, GuestPayment::whereNotNull('saved_card_id')->count()));
    }
}
