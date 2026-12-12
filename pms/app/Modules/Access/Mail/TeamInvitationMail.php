<?php

namespace App\Modules\Access\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Invitación a unirse al equipo de un cliente, con el enlace para elegir la contraseña. */
class TeamInvitationMail extends Mailable
{
    public function __construct(public string $inviteeName, public string $tenant, public ?string $inviter, public string $url, public int $days) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Te han invitado a :tenant en Kaku', ['tenant' => $this->tenant]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.team-invitation', with: [
            'name' => explode(" ", $this->inviteeName)[0],
            'tenant' => $this->tenant,
            'inviter' => $this->inviter,
            'url' => $this->url,
            'days' => $this->days,
        ]);
    }
}
