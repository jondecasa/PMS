<?php

namespace App\Modules\Billing;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\InvoicingError;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use RuntimeException;

/**
 * Factura legal (Verifactu) de cada cobro de suscripción, emitida por la
 * empresa del PMS (el cliente "plataforma") al cliente que paga.
 *
 * Se emite ANTES de cobrar y es la fuente de los importes: Stripe cobra
 * exactamente su base y su cuota de IVA.
 */
class PlatformInvoicer
{
    public const VAT_RATE = '21.00';

    public function __construct(private TenantContext $context, private Invoicing $invoicing) {}

    public static function platformTenant(): Tenant
    {
        return Tenant::where('slug', config('billing.issuer.tenant'))->first()
            ?? throw new RuntimeException('Falta la empresa emisora de las facturas de suscripción: ejecuta php artisan platform:setup.');
    }

    public static function isPlatform(string $tenantId): bool
    {
        return Tenant::whereKey($tenantId)->value('slug') === config('billing.issuer.tenant');
    }

    /** Emite (una sola vez) la factura del cobro y deja enlazados número e importes. */
    public function issueFor(SubscriptionCharge $charge, DirectoryTenant $customer): SubscriptionCharge
    {
        if ($charge->platform_invoice_id) {
            return $charge;
        }

        $data = $this->customerData($customer);
        $type = $data['tax_id'] ? 'F1' : 'F2';
        $snapshot = UsageSnapshot::find($charge->usage_snapshot_id);

        $lines = array_map(function ($l) {
            $vat = number_format(round((float) $l['amount'] * (float) self::VAT_RATE / 100, 2), 2, '.', '');

            return [
                'description' => $l['description'],
                'quantity' => '1.00',
                'unit_price' => bcadd($l['amount'], $vat, 2),
                'amount' => bcadd($l['amount'], $vat, 2), // con IVA
                'vat_rate' => self::VAT_RATE,
                'base' => $l['amount'],                   // sin IVA, tal cual la tarifa
                'vat' => $vat,
            ];
        }, $charge->lines);

        try {
            $invoice = $this->context->run(self::platformTenant(), fn () => $this->invoicing->issueLines(
                LegalEntity::orderBy('created_at')->firstOrFail(),
                Property::orderBy('created_at')->firstOrFail()->id,
                $type,
                $data,
                'Suscripción a '.config('app.name').", {$charge->period}".($charge->property_name ? " · {$charge->property_name}" : '').($snapshot ? " ({$snapshot->billable_units} unidades)" : ''),
                $lines,
                null,
                config('billing.issuer.simplified_limit'),
            ));
        } catch (InvoicingError $e) {
            $charge->update(['invoice_error' => $e->getMessage()]);
            throw $e;
        }

        $charge->update([
            'platform_invoice_id' => $invoice->id,
            'invoice_number' => $invoice->number,
            'invoice_error' => null,
            // Los importes de la factura legal mandan (redondeo de IVA por línea).
            'net' => $invoice->base_total,
            'vat' => $invoice->vat_total,
            'total' => $invoice->total,
        ]);

        return $charge->refresh();
    }

    /** Factura del cobro, leída en el contexto de la plataforma (solo lectura). */
    public function invoiceOf(SubscriptionCharge $charge): ?Invoice
    {
        if (! $charge->platform_invoice_id) {
            return null;
        }

        return $this->context->run(self::platformTenant(), fn () => Invoice::with('lines', 'legalEntity', 'property', 'records', 'rectified:id,number,issue_date')
            ->find($charge->platform_invoice_id));
    }

    /**
     * Datos fiscales del cliente: los de facturación de la suscripción o, si
     * no los ha rellenado, los de su primera sociedad.
     *
     * @return array{name: ?string, tax_id: ?string, address: ?string, country: string}
     */
    public function customerData(DirectoryTenant $t): array
    {
        if ($t->billing_tax_id) {
            return ['name' => $t->billing_name ?: $t->name, 'tax_id' => strtoupper($t->billing_tax_id), 'address' => $t->billing_address, 'country' => $t->billing_country ?: 'ES'];
        }

        $local = Tenant::find($t->id);
        $entity = $local ? $this->context->run($local, fn () => LegalEntity::whereNotNull('tax_id')->orderBy('created_at')->first()) : null;

        return [
            'name' => $entity?->name ?? $t->billing_name ?? $t->name,
            'tax_id' => $entity?->tax_id,
            'address' => $entity ? trim(implode(', ', array_filter([$entity->address, trim(($entity->postal_code ?? '').' '.($entity->city ?? ''))])), ', ') ?: null : $t->billing_address,
            'country' => 'ES',
        ];
    }
}
