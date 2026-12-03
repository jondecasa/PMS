<?php

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;
use Stripe\StripeClient;

/**
 * Stripe Connect con cuentas Standard: cada sociedad tiene su propia cuenta
 * de Stripe; los cobros son "directos" en ella (el dinero, las disputas y las
 * comisiones de Stripe son suyos). La plataforma NO cobra comisión: no se
 * envía application_fee_amount.
 */
class StripeConnectProvider implements GuestPaymentProvider, StripeConnectOnboarding
{
    public function __construct(private StripeClient $stripe) {}

    // ---------- alta de la cuenta ----------

    public function createAccount(string $email, string $businessName, array $metadata): string
    {
        return $this->stripe->accounts->create([
            'type' => 'standard',
            'country' => 'ES',
            'email' => $email,
            'business_profile' => ['name' => $businessName],
            'metadata' => $metadata,
        ], ['idempotency_key' => 'acct-'.$metadata['legal_entity_id']])->id;
    }

    public function onboardingUrl(string $accountId, string $returnUrl, string $refreshUrl): string
    {
        return $this->stripe->accountLinks->create([
            'account' => $accountId,
            'type' => 'account_onboarding',
            'return_url' => $returnUrl,
            'refresh_url' => $refreshUrl,
        ])->url;
    }

    public function accountReady(string $accountId): bool
    {
        $acct = $this->stripe->accounts->retrieve($accountId);

        return (bool) $acct->charges_enabled && (bool) $acct->details_submitted;
    }

    // ---------- cobros ----------

    public function start(GuestPayment $p, PaymentAccount $a, array $urls): array
    {
        $session = $this->stripe->checkout->sessions->create([
            'mode' => 'payment',
            'locale' => 'es',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => 'eur', 'unit_amount' => RedsysProvider::cents($p->amount), 'product_data' => ['name' => $p->description]],
            ]],
            'payment_intent_data' => [
                'capture_method' => $p->kind === 'preauth' ? 'manual' : 'automatic',
                'metadata' => ['guest_payment_id' => $p->id, 'tenant_id' => $p->tenant_id],
            ],
            'metadata' => ['guest_payment_id' => $p->id, 'tenant_id' => $p->tenant_id],
            'success_url' => $urls['ok'].(str_contains($urls['ok'], '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $urls['ko'],
        ], ['stripe_account' => $a->stripe_account_id, 'idempotency_key' => "guest-payment-{$p->id}"]);

        return ['redirect' => $session->url, 'checkout_ref' => $session->id];
    }

    public function confirm(GuestPayment $p, PaymentAccount $a, array $input): array
    {
        if (! $p->checkout_ref) {
            return ['status' => 'invalid'];
        }
        // Nunca se fía de la URL de vuelta: se consulta a Stripe.
        $s = $this->stripe->checkout->sessions->retrieve($p->checkout_ref, ['expand' => ['payment_intent']], ['stripe_account' => $a->stripe_account_id]);
        $pi = $s->payment_intent;

        return match (true) {
            $pi && $pi->status === 'requires_capture' => ['status' => 'authorized', 'provider_ref' => $pi->id],
            $s->payment_status === 'paid' => ['status' => 'paid', 'provider_ref' => $pi?->id],
            $s->status === 'expired' => ['status' => 'failed', 'failure' => 'La sesión de pago caducó.'],
            default => ['status' => 'pending'],
        };
    }

    public function capture(GuestPayment $p, PaymentAccount $a, string $amount): void
    {
        $this->stripe->paymentIntents->capture($p->provider_ref, ['amount_to_capture' => RedsysProvider::cents($amount)],
            ['stripe_account' => $a->stripe_account_id, 'idempotency_key' => "capture-{$p->id}"]);
    }

    public function release(GuestPayment $p, PaymentAccount $a): void
    {
        $this->stripe->paymentIntents->cancel($p->provider_ref, [], ['stripe_account' => $a->stripe_account_id, 'idempotency_key' => "release-{$p->id}"]);
    }

    public function refund(GuestPayment $p, PaymentAccount $a, string $amount): void
    {
        $this->stripe->refunds->create(['payment_intent' => $p->provider_ref, 'amount' => RedsysProvider::cents($amount)],
            ['stripe_account' => $a->stripe_account_id, 'idempotency_key' => "refund-{$p->id}-".bcadd((string) $p->refunded_amount, $amount, 2)]);
    }
}
