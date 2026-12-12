<?php

namespace App\Modules\Payments\Mail;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso al huésped de un cargo hecho con la tarjeta que dejó guardada. */
class SavedCardChargeMail extends Mailable
{
    public function __construct(public GuestPayment $payment, public Reservation $reservation, public string $card) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Cargo en tu tarjeta: :property', ['property' => $this->reservation->property->name]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.saved-card-charge', with: [
            'name' => explode(' ', $this->reservation->holder_name)[0],
            'amount' => \App\Support\Money::format($this->payment->amount),
            'property' => $this->reservation->property->name,
            'code' => $this->reservation->code,
            'arrival' => $this->reservation->arrival->format('d/m/Y'),
            'departure' => $this->reservation->departure->format('d/m/Y'),
        ]);
    }
}
