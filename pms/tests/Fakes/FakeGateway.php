<?php

namespace Tests\Fakes;

use App\Modules\Billing\Payments\PaymentGateway;

/** Pasarela de pruebas: registra las llamadas y responde lo que se le pida. */
class FakeGateway implements PaymentGateway
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $calls = [];
    public string $nextStatus = 'paid';
    public string $customerForSession = '';

    public function mode(): string
    {
        return 'stripe';
    }

    public function createCustomer(string $tenantId, string $name, string $email): string
    {
        $this->calls[] = ['createCustomer', func_get_args()];

        return $this->customerForSession = 'cus_test_'.substr(md5($tenantId), 0, 8);
    }

    public function setupUrl(string $customerId, string $tenantId, string $successUrl, string $cancelUrl): string
    {
        $this->calls[] = ['setupUrl', func_get_args()];

        return 'https://checkout.stripe.test/c/pay/cs_test_123';
    }

    public function completeSetup(string $sessionId): array
    {
        $this->calls[] = ['completeSetup', func_get_args()];

        return ['customer_id' => $this->customerForSession, 'summary' => 'Visa ···4242'];
    }

    public function portalUrl(string $customerId, string $returnUrl): string
    {
        return 'https://billing.stripe.test/p/session/test';
    }

    public function chargeInvoice(string $customerId, array $lines, int $vatRate, string $description, array $metadata, string $idempotencyKey): array
    {
        $this->calls[] = ['chargeInvoice', func_get_args()];

        return ['id' => 'in_test_'.substr(md5($idempotencyKey), 0, 10), 'status' => $this->nextStatus, 'hosted_url' => 'https://invoice.stripe.test/i/1',
            'failure' => $this->nextStatus === 'failed' ? 'Your card was declined.' : null];
    }

    public function retryInvoice(string $invoiceId, string $idempotencyKey): array
    {
        $this->calls[] = ['retryInvoice', func_get_args()];

        return ['id' => $invoiceId, 'status' => $this->nextStatus, 'hosted_url' => 'https://invoice.stripe.test/i/1', 'failure' => null];
    }

    public function count(string $method): int
    {
        return count(array_filter($this->calls, fn ($c) => $c[0] === $method));
    }
}
