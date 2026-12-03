<?php

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;

/**
 * Stripe Connect simulado (sin STRIPE_SECRET): la cuenta queda conectada al
 * momento y el pago se hace en una página local que imita la de Stripe.
 */
class SimulatedStripeConnect implements GuestPaymentProvider, StripeConnectOnboarding
{
    public function createAccount(string $email, string $businessName, array $metadata): string
    {
        return 'acct_sim_'.substr(hash('sha256', $metadata['legal_entity_id']), 0, 12);
    }

    public function onboardingUrl(string $accountId, string $returnUrl, string $refreshUrl): string
    {
        return $returnUrl;
    }

    public function accountReady(string $accountId): bool
    {
        return true;
    }

    public function start(GuestPayment $p, PaymentAccount $a, array $urls): array
    {
        return ['redirect' => $urls['simulated'] ?? $urls['ok'], 'checkout_ref' => 'cs_sim_'.$p->id];
    }

    /** En la simulación, el formulario local envía simulated_result=ok|ko. */
    public function confirm(GuestPayment $p, PaymentAccount $a, array $input): array
    {
        return match ($input['simulated_result'] ?? null) {
            'ok' => ['status' => $p->kind === 'preauth' ? 'authorized' : 'paid', 'provider_ref' => 'pi_sim_'.substr($p->id, 0, 8)],
            'ko' => ['status' => 'failed', 'failure' => 'Tarjeta rechazada (simulado).'],
            default => ['status' => 'pending'],
        };
    }

    public function capture(GuestPayment $p, PaymentAccount $a, string $amount): void {}

    public function release(GuestPayment $p, PaymentAccount $a): void {}

    public function refund(GuestPayment $p, PaymentAccount $a, string $amount): void {}
}
