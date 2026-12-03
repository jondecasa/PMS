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
        return new Envelope(subject: ($this->payment->kind === 'preauth' ? 'Fianza de tu reserva en ' : 'Pago de tu reserva en ').$this->propertyName);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-payment-link', with: [
            'name' => explode(' ', $this->payment->reservation->holder_name)[0],
            'amount' => number_format((float) $this->payment->amount, 2, ',', '.'),
            'preauth' => $this->payment->kind === 'preauth',
            'property' => $this->propertyName,
            'url' => $this->url,
            'days' => \App\Modules\Payments\GuestPayments::LINK_DAYS,
        ]);
    }
}
