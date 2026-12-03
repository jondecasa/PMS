<?php

namespace App\Modules\Payments\Providers;

/** Alta de la cuenta Stripe (Standard) de una sociedad. */
interface StripeConnectOnboarding
{
    /** @param  array{tenant_id: string, legal_entity_id: string}  $metadata */
    public function createAccount(string $email, string $businessName, array $metadata): string;

    public function onboardingUrl(string $accountId, string $returnUrl, string $refreshUrl): string;

    public function accountReady(string $accountId): bool;
}
