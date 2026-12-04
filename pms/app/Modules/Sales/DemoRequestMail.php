<?php

namespace App\Modules\Sales;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Petición de demo desde la portada, para el equipo de ventas (responder = al interesado). */
class DemoRequestMail extends Mailable
{
    /** @param  array<string, mixed>  $lead */
    public function __construct(public array $lead) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: [new Address($this->lead['email'], $this->lead['name'])],
            subject: 'Petición de demo: '.($this->lead['property'] ?: $this->lead['name']),
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.demo-request', with: ['lead' => $this->lead]);
    }
}
