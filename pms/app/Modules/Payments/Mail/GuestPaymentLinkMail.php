<?php

namespace App\Modules\Payments\Mail;

use App\Modules\Payments\Models\GuestPayment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email al huésped con el enlace de pago (o de fianza). */
class GuestPaymentLinkMail extends Mailable
{
    public function __construct(public GuestPayment $payment, public string $url, public string $propertyName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->payment->kind === 'preauth'
            ? __('Fianza de tu reserva en :property', ['property' => $this->propertyName])
            : __('Pago de tu reserva en :property', ['property' => $this->propertyName]));
    }

    /** Va en el idioma de quien lo envía; la página del enlace, en el del navegador del huésped. */
    public function content(): Content
    {
        return new Content(text: 'mail.guest-payment-link', with: [
            'name' => explode(' ', $this->payment->reservation->holder_name)[0],
            'amount' => \App\Support\Money::format($this->payment->amount),
            'preauth' => $this->payment->kind === 'preauth',
            'property' => $this->propertyName,
            'url' => $this->url,
            'days' => \App\Modules\Payments\GuestPayments::LINK_DAYS,
        ]);
    }
}
