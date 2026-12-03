<?php

namespace App\Modules\Billing\Payments;

/**
 * Pasarela de cobro de la suscripción. El precio lo calcula el PMS (tarifa
 * versionada); la pasarela solo guarda el método de pago y cobra facturas.
 */
interface PaymentGateway
{
    public function mode(): string; // 'stripe' | 'simulated'

    public function createCustomer(string $tenantId, string $name, string $email): string;

    /** URL donde el cliente añade tarjeta o domiciliación SEPA. */
    public function setupUrl(string $customerId, string $tenantId, string $successUrl, string $cancelUrl): string;

    /**
     * Completa el alta del método de pago tras volver de la pasarela.
     *
     * @return array{customer_id: string, summary: string}
     */
    public function completeSetup(string $sessionId): array;

    /** Portal del cliente: cambiar método de pago, descargar recibos. */
    public function portalUrl(string $customerId, string $returnUrl): string;

    /**
     * Crea la factura con sus líneas (IVA aparte) y la cobra al método por defecto.
     *
     * @param  array<int, array{description: string, amount_cents: int}>  $lines
     * @param  array<string, string>  $metadata
     * @return array{id: string, status: 'paid'|'open'|'failed', hosted_url: ?string, failure: ?string}
     */
    public function chargeInvoice(string $customerId, array $lines, int $vatRate, string $description, array $metadata, string $idempotencyKey): array;

    /**
     * Reintenta cobrar una factura ya emitida (tras un fallo).
     *
     * @return array{id: string, status: 'paid'|'open'|'failed', hosted_url: ?string, failure: ?string}
     */
    public function retryInvoice(string $invoiceId, string $idempotencyKey): array;
}
