<?php

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;

/**
 * Pasarela de cobro a huéspedes (Stripe Connect o Redsys). Recepción usa
 * siempre las mismas operaciones, sea cual sea la pasarela de la sociedad.
 */
interface GuestPaymentProvider
{
    /**
     * Inicia el pago: o una URL a la que redirigir, o un formulario firmado
     * que el navegador envía a la pasarela.
     *
     * @param  array{ok: string, ko: string, notify: string}  $urls
     * @return array{redirect?: string, form?: array{action: string, fields: array<string, string>}, checkout_ref?: string}
     */
    public function start(GuestPayment $p, PaymentAccount $a, array $urls): array;

    /**
     * Comprueba con la pasarela (o con su firma) el resultado del pago.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: 'paid'|'authorized'|'failed'|'pending'|'invalid', provider_ref?: ?string, failure?: ?string}
     */
    public function confirm(GuestPayment $p, PaymentAccount $a, array $input): array;

    public function capture(GuestPayment $p, PaymentAccount $a, string $amount): void;

    public function release(GuestPayment $p, PaymentAccount $a): void;

    public function refund(GuestPayment $p, PaymentAccount $a, string $amount): void;
}
