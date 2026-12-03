<?php

namespace App\Modules\GuestEmails;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email al huésped con el texto ya preparado (plantilla con los datos de la reserva). */
class GuestMessageMail extends Mailable
{
    public function __construct(public string $subjectLine, public string $body, public string $fromName, public ?string $replyToAddress = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->fromName),
            replyTo: $this->replyToAddress ? [new Address($this->replyToAddress, $this->fromName)] : [],
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.guest-message', with: ['body' => $this->body]);
    }
}
