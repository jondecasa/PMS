<?php

namespace App\Modules\Billing;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Billing\Payments\PaymentGateway;
use App\Modules\Invoicing\InvoicingError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cobro de la suscripción. El importe sale de la foto mensual de uso
 * (UsageSnapshot) con la tarifa del cliente; la pasarela solo cobra.
 *
 * Garantías:
 *  - Se cobra por alojamiento: un cobro (y una factura) por alojamiento y mes.
 *  - Un único cobro por alojamiento y mes (índice único + idempotencia en Stripe).
 *  - Repetir el cobro de un mes ya pagado o pendiente no vuelve a cobrar.
 *  - Un cobro fallido se reintenta sobre la MISMA factura de Stripe.
 *  - Cada evento de webhook se procesa una sola vez.
 */
class SubscriptionBilling
{
    public const VAT_RATE = 21;

    public function __construct(private PaymentGateway $gateway, private PlatformInvoicer $invoicer) {}

    public function mode(): string
    {
        return $this->gateway->mode();
    }

    /** URL para añadir o cambiar el método de pago. */
    public function startSetup(DirectoryTenant $t, string $email, string $successUrl, string $cancelUrl): string
    {
        $customer = $this->ensureCustomer($t, $email);

        return $this->gateway->setupUrl($customer, $t->id, $successUrl, $cancelUrl);
    }

    public function completeSetup(DirectoryTenant $t, string $sessionId): void
    {
        $result = $this->gateway->completeSetup($sessionId);
        if ($result['customer_id'] !== '' && $result['customer_id'] !== $t->stripe_customer_id) {
            throw new RuntimeException('La sesión de pago no corresponde a este cliente.');
        }

        $t->forceFill([
            'payment_method' => $result['summary'],
            'billing_status' => $t->billing_status === 'past_due' ? 'past_due' : 'active',
        ])->save();

        // Si había un cobro fallido, se reintenta con el método nuevo.
        $failed = SubscriptionCharge::where('tenant_id', $t->id)->where('status', 'failed')->orderBy('period')->get();
        foreach ($failed as $c) {
            $this->chargeSnapshot($t, UsageSnapshot::findOrFail($c->usage_snapshot_id));
        }
    }

    public function portalUrl(DirectoryTenant $t, string $returnUrl): string
    {
        if (! $t->stripe_customer_id) {
            throw new RuntimeException('Aún no hay método de pago.');
        }

        return $this->gateway->portalUrl($t->stripe_customer_id, $returnUrl);
    }

    /**
     * Cobra el mes indicado: un cobro por cada alojamiento con foto de uso.
     *
     * @return \Illuminate\Support\Collection<int, SubscriptionCharge>
     */
    public function charge(DirectoryTenant $t, string $period): \Illuminate\Support\Collection
    {
        $snapshots = UsageSnapshot::where('tenant_id', $t->id)->where('period', $period)->orderBy('id')->get();
        if ($snapshots->isEmpty()) {
            throw new RuntimeException("No hay foto de uso de {$period} para {$t->slug}: ejecuta billing:snapshot.");
        }

        return $snapshots->map(fn (UsageSnapshot $s) => $this->chargeSnapshot($t, $s))->values();
    }

    /** Cobra un alojamiento (una foto de uso) de un mes. */
    public function chargeSnapshot(DirectoryTenant $t, UsageSnapshot $snapshot): SubscriptionCharge
    {
        $period = $snapshot->period;
        $charge = $this->chargeRecord($t, $snapshot);

        if (in_array($charge->status, ['paid', 'open', 'void'], true)) {
            return $charge; // ya cobrado o en curso: nunca dos veces
        }

        // 1) Factura legal (Verifactu) antes de cobrar: el servicio ya se prestó,
        //    se factura aunque aún no haya método de pago. Una sola vez por cobro.
        try {
            $charge = $this->invoicer->issueFor($charge, $t);
        } catch (InvoicingError $e) {
            $charge->update(['status' => 'pending', 'failure_message' => 'Sin factura: '.$e->getMessage()]);

            return $charge->refresh(); // sin factura no se cobra
        }

        if (! $t->stripe_customer_id || ! $t->payment_method) {
            $charge->update(['status' => 'pending', 'failure_message' => 'Sin método de pago.']);

            return $charge;
        }

        $charge->increment('attempts');
        $key = "subscription-{$t->id}-{$period}".($snapshot->property_id ? "-{$snapshot->property_id}" : '');
        $result = $charge->stripe_invoice_id
            ? $this->gateway->retryInvoice($charge->stripe_invoice_id, "{$key}-retry-{$charge->attempts}")
            // 2) Stripe cobra EXACTAMENTE la factura: sus bases y su cuota de IVA como
            //    línea propia (sin que Stripe recalcule impuestos ni redondee distinto).
            : $this->gateway->chargeInvoice(
                $t->stripe_customer_id,
                [
                    ...array_map(fn ($l) => ['description' => $l['description'], 'amount_cents' => self::cents($l['amount'])], $charge->lines),
                    ['description' => 'IVA '.self::VAT_RATE.' %', 'amount_cents' => self::cents((string) $charge->vat)],
                ],
                "Factura {$charge->invoice_number} · suscripción ".config('app.name')." {$period}".($snapshot->property_name ? " · {$snapshot->property_name}" : '')." · {$snapshot->billable_units} unidades",
                ['tenant_id' => $t->id, 'period' => $period, 'property_id' => (string) $snapshot->property_id, 'invoice_number' => (string) $charge->invoice_number, 'billing_email' => (string) $t->billing_email],
                $key,
            );

        $this->applyResult($charge, $result);

        return $charge->refresh();
    }

    /**
     * Procesa un evento de Stripe (ya verificado). Idempotente.
     *
     * @param  array{id: string, type: string, data: array{object: array<string, mixed>}}  $event
     */
    public function handleEvent(array $event): bool
    {
        // Sin excepción: en PostgreSQL un INSERT fallido aborta la transacción que lo envuelva.
        if (DB::connection('directory')->table('stripe_events')->insertOrIgnore(['id' => $event['id'], 'type' => $event['type'], 'processed_at' => now()]) === 0) {
            return false; // ya procesado
        }

        $o = $event['data']['object'];
        $charge = isset($o['id']) && str_starts_with((string) $o['id'], 'in_')
            ? SubscriptionCharge::where('stripe_invoice_id', $o['id'])->first()
            : null;

        match ($event['type']) {
            'checkout.session.completed' => $this->setupFromWebhook($o),
            'invoice.paid' => $charge && $this->applyResult($charge, ['id' => $o['id'], 'status' => 'paid', 'hosted_url' => $o['hosted_invoice_url'] ?? null, 'failure' => null]),
            'invoice.payment_failed' => $charge && $this->applyResult($charge, ['id' => $o['id'], 'status' => 'failed', 'hosted_url' => $o['hosted_invoice_url'] ?? null,
                'failure' => $o['last_finalization_error']['message'] ?? 'El banco rechazó el cobro.']),
            'invoice.voided' => $charge?->update(['status' => 'void']),
            default => null,
        };

        return true;
    }

    private function setupFromWebhook(array $session): void
    {
        if (($session['mode'] ?? null) !== 'setup') {
            return;
        }
        $t = DirectoryTenant::where('stripe_customer_id', $session['customer'] ?? '')->first();
        if ($t && ! $t->payment_method) {
            $this->completeSetup($t, $session['id']);
        }
    }

    private function ensureCustomer(DirectoryTenant $t, string $email): string
    {
        if (! $t->stripe_customer_id) {
            $t->forceFill([
                'stripe_customer_id' => $this->gateway->createCustomer($t->id, $t->name, $email),
                'billing_email' => $email,
            ])->save();
        }

        return $t->stripe_customer_id;
    }

    /** Registro del cobro del mes (uno por alojamiento y mes), con importes congelados de la foto. */
    private function chargeRecord(DirectoryTenant $t, UsageSnapshot $s): SubscriptionCharge
    {
        $find = fn () => SubscriptionCharge::where('tenant_id', $t->id)->where('period', $s->period)
            ->when($s->property_id, fn ($q) => $q->where('property_id', $s->property_id), fn ($q) => $q->whereNull('property_id'))->first();
        $existing = $find();
        if ($existing) {
            return $existing;
        }

        $quote = PriceList::version($s->price_list)->quote($s->billable_units, 'monthly');
        $net = $quote->monthly;
        $vat = number_format(round((float) $net * self::VAT_RATE / 100, 2), 2, '.', '');

        try {
            return SubscriptionCharge::create([
                'tenant_id' => $t->id,
                'period' => $s->period,
                'property_id' => $s->property_id,
                'property_name' => $s->property_name,
                'usage_snapshot_id' => $s->id,
                'net' => $net,
                'vat' => $vat,
                'total' => bcadd($net, $vat, 2),
                'lines' => $quote->displayLines(),
                'status' => 'pending',
            ]);
        } catch (QueryException) {
            // Otro proceso lo creó a la vez: se usa el suyo.
            return $find() ?? throw new RuntimeException("No se pudo registrar el cobro de {$s->period}.");
        }
    }

    /** @param  array{id: string, status: string, hosted_url: ?string, failure: ?string}  $r */
    private function applyResult(SubscriptionCharge $charge, array $r): bool
    {
        if ($charge->status === 'paid' && $r['status'] !== 'paid') {
            return false; // un evento atrasado no deshace un pago
        }

        $charge->update([
            'stripe_invoice_id' => $r['id'],
            'status' => $r['status'],
            'hosted_invoice_url' => $r['hosted_url'] ?? $charge->hosted_invoice_url,
            'failure_message' => $r['failure'],
            'paid_at' => $r['status'] === 'paid' ? now() : null,
        ]);

        $tenant = DirectoryTenant::find($charge->tenant_id);
        $hasFailed = SubscriptionCharge::where('tenant_id', $charge->tenant_id)->where('status', 'failed')->exists();
        $tenant?->forceFill([
            'billing_status' => $hasFailed ? 'past_due' : ($tenant->payment_method ? 'active' : 'no_method'),
            // El mes de gracia cuenta desde el primer fallo, aunque fallen más cuotas después.
            'past_due_since' => $hasFailed ? ($tenant->past_due_since ?? now()) : null,
        ])->save();

        return true;
    }

    public static function cents(string $amount): int
    {
        return (int) bcmul($amount, '100', 0);
    }
}
