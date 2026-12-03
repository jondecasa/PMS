<?php

namespace App\Modules\Billing\Payments;

use Illuminate\Support\Facades\Cache;
use Stripe\Exception\CardException;
use Stripe\StripeClient;

/**
 * Stripe real (claves sk_test_… en pruebas, sk_live_… en producción).
 *
 * - Método de pago: Checkout en modo "setup" (tarjeta o adeudo SEPA) y se
 *   fija como método por defecto de las facturas del cliente.
 * - Cobro: factura de Stripe con una línea por concepto y el IVA como
 *   TaxRate; cobro automático. SEPA se confirma días después por webhook.
 * - Todas las escrituras llevan clave de idempotencia: un reintento nunca
 *   crea un segundo cliente, factura o cobro.
 */
class StripeGateway implements PaymentGateway
{
    public function __construct(private StripeClient $stripe) {}

    public function mode(): string
    {
        return 'stripe';
    }

    public function createCustomer(string $tenantId, string $name, string $email): string
    {
        return $this->stripe->customers->create([
            'name' => $name,
            'email' => $email,
            'preferred_locales' => ['es'],
            'metadata' => ['tenant_id' => $tenantId],
        ], ['idempotency_key' => "customer-{$tenantId}"])->id;
    }

    public function setupUrl(string $customerId, string $tenantId, string $successUrl, string $cancelUrl): string
    {
        return $this->stripe->checkout->sessions->create([
            'mode' => 'setup',
            'customer' => $customerId,
            'currency' => 'eur',
            'payment_method_types' => ['card', 'sepa_debit'],
            'locale' => 'es',
            'success_url' => $successUrl.(str_contains($successUrl, '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
            'metadata' => ['tenant_id' => $tenantId],
        ])->url;
    }

    public function completeSetup(string $sessionId): array
    {
        $session = $this->stripe->checkout->sessions->retrieve($sessionId, ['expand' => ['setup_intent.payment_method']]);
        $pm = $session->setup_intent->payment_method;

        $this->stripe->customers->update($session->customer, [
            'invoice_settings' => ['default_payment_method' => $pm->id],
        ]);

        $summary = match ($pm->type) {
            'card' => ucfirst($pm->card->brand).' ···'.$pm->card->last4,
            'sepa_debit' => 'SEPA ···'.$pm->sepa_debit->last4,
            default => ucfirst($pm->type),
        };

        return ['customer_id' => $session->customer, 'summary' => $summary];
    }

    public function portalUrl(string $customerId, string $returnUrl): string
    {
        return $this->stripe->billingPortal->sessions->create([
            'customer' => $customerId,
            'return_url' => $returnUrl,
            'locale' => 'es',
        ])->url;
    }

    public function chargeInvoice(string $customerId, array $lines, int $vatRate, string $description, array $metadata, string $idempotencyKey): array
    {
        $taxRate = $this->taxRate($vatRate);

        $invoice = $this->stripe->invoices->create([
            'customer' => $customerId,
            'currency' => 'eur',
            'collection_method' => 'charge_automatically',
            'auto_advance' => true,
            'pending_invoice_items_behavior' => 'exclude',
            'description' => $description,
            'metadata' => $metadata,
        ], ['idempotency_key' => "{$idempotencyKey}-invoice"]);

        foreach ($lines as $i => $line) {
            $this->stripe->invoiceItems->create([
                'customer' => $customerId,
                'invoice' => $invoice->id,
                'currency' => 'eur',
                'amount' => $line['amount_cents'],
                'description' => $line['description'],
                'tax_rates' => [$taxRate],
            ], ['idempotency_key' => "{$idempotencyKey}-line-{$i}"]);
        }

        $this->stripe->invoices->finalizeInvoice($invoice->id, [], ['idempotency_key' => "{$idempotencyKey}-finalize"]);

        return $this->pay($invoice->id, "{$idempotencyKey}-pay");
    }

    public function retryInvoice(string $invoiceId, string $idempotencyKey): array
    {
        return $this->pay($invoiceId, $idempotencyKey);
    }

    private function pay(string $invoiceId, string $key): array
    {
        try {
            $inv = $this->stripe->invoices->pay($invoiceId, [], ['idempotency_key' => $key]);
        } catch (CardException $e) {
            $inv = $this->stripe->invoices->retrieve($invoiceId);

            return ['id' => $inv->id, 'status' => 'failed', 'hosted_url' => $inv->hosted_invoice_url, 'failure' => $e->getMessage()];
        }

        // SEPA: queda "open" hasta que el banco confirma (llega por webhook invoice.paid).
        return ['id' => $inv->id, 'status' => $inv->status === 'paid' ? 'paid' : 'open', 'hosted_url' => $inv->hosted_invoice_url, 'failure' => null];
    }

    /** TaxRate del IVA: el configurado o uno creado una vez y recordado. */
    private function taxRate(int $rate): string
    {
        return config('services.stripe.tax_rate_id') ?: Cache::rememberForever("stripe:tax-rate:{$rate}", fn () => $this->stripe->taxRates->create([
            'display_name' => 'IVA',
            'percentage' => $rate,
            'inclusive' => false,
            'country' => 'ES',
            'jurisdiction' => 'ES',
            'description' => "IVA {$rate} %",
        ], ['idempotency_key' => "tax-rate-iva-{$rate}"])->id);
    }
}
