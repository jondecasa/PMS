<?php

namespace App\Modules\Billing\Payments;

use Illuminate\Support\Str;

/**
 * Pasarela simulada: se usa cuando no hay STRIPE_SECRET configurado.
 * Permite recorrer todo el flujo en local sin cuenta de Stripe.
 *
 * - El alta del método de pago vuelve directamente a la URL de éxito y
 *   registra "Visa ···4242 (simulada)".
 * - Los cobros se dan por pagados, salvo que el email de facturación
 *   contenga "fallo" (para probar el flujo de impago).
 */
class SimulatedGateway implements PaymentGateway
{
    public function mode(): string
    {
        return 'simulated';
    }

    public function createCustomer(string $tenantId, string $name, string $email): string
    {
        return 'cus_sim_'.substr(hash('sha256', $tenantId), 0, 14);
    }

    public function setupUrl(string $customerId, string $tenantId, string $successUrl, string $cancelUrl): string
    {
        return $successUrl.(str_contains($successUrl, '?') ? '&' : '?').'session_id=cs_sim_'.Str::random(16);
    }

    public function completeSetup(string $sessionId): array
    {
        return ['customer_id' => '', 'summary' => 'Visa ···4242 (simulada)'];
    }

    public function portalUrl(string $customerId, string $returnUrl): string
    {
        return $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'portal=simulado';
    }

    public function chargeInvoice(string $customerId, array $lines, int $vatRate, string $description, array $metadata, string $idempotencyKey): array
    {
        $fails = str_contains($metadata['billing_email'] ?? '', 'fallo');

        return [
            'id' => 'in_sim_'.substr(hash('sha256', $idempotencyKey), 0, 16),
            'status' => $fails ? 'failed' : 'paid',
            'hosted_url' => null,
            'failure' => $fails ? 'Tarjeta rechazada (simulado).' : null,
        ];
    }

    public function retryInvoice(string $invoiceId, string $idempotencyKey): array
    {
        return ['id' => $invoiceId, 'status' => 'paid', 'hosted_url' => null, 'failure' => null];
    }
}
