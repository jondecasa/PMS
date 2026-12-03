<?php

namespace App\Modules\Reservations\Mail;

use App\Modules\Reservations\Models\Reservation;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email al huésped con el enlace de check-in online. */
class CheckinLinkMail extends Mailable
{
    public function __construct(public Reservation $reservation, public string $url, public string $propertyName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Agiliza tu llegada a :property', ['property' => $this->propertyName]));
    }

    /** Va en el idioma de quien lo envía; la página del enlace, en el del navegador del huésped. */
    public function content(): Content
    {
        return new Content(text: 'mail.checkin-link', with: [
            'name' => explode(' ', $this->reservation->holder_name)[0],
            'arrival' => $this->reservation->arrival->format('d/m/Y'),
            'property' => $this->propertyName,
            'url' => $this->url,
        ]);
    }
}
