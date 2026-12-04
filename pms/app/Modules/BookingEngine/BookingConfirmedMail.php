<?php

namespace App\Modules\BookingEngine;

use App\Modules\Reservations\Models\Reservation;
use App\Support\Money;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email al huésped que reserva y paga en la web: los datos de su reserva. */
class BookingConfirmedMail extends Mailable
{
    public function __construct(public Reservation $reservation) {}

    public function envelope(): Envelope
    {
        $p = $this->reservation->property;

        return new Envelope(
            from: new Address(config('mail.from.address'), $p->name),
            replyTo: $p->reply_to ? [new Address($p->reply_to, $p->name)] : [],
            subject: __('Reserva confirmada en :property · :code', ['property' => $p->name, 'code' => $this->reservation->code]),
        );
    }

    public function content(): Content
    {
        $r = $this->reservation;
        $p = $r->property;
        $pending = bcsub(bcadd((string) $r->total, (string) ($r->extras ?? '0'), 2), (string) $r->paid, 2);

        return new Content(text: 'mail.booking-confirmed', with: [
            'name' => explode(' ', $r->holder_name)[0],
            'property' => $p->name,
            'address' => trim(implode(', ', array_filter([$p->address, $p->city]))),
            'code' => $r->code,
            'arrival' => $r->arrival->locale(app()->getLocale())->isoFormat('dddd, LL'),
            'departure' => $r->departure->locale(app()->getLocale())->isoFormat('dddd, LL'),
            'nights' => $r->nights(),
            'room' => $r->unit?->unitType?->name ?? $r->unit?->name,
            'adults' => $r->adults,
            'children' => $r->children,
            // Extras del catálogo elegidos al reservar (u otros cargos ya en la ficha).
            'extras' => $r->charges()->whereNull('voided_at')->orderBy('created_at')->get()
                ->map(fn ($c) => $c->concept.((float) $c->quantity !== 1.0 ? ' × '.rtrim(rtrim((string) $c->quantity, '0'), '.') : '').' · '.Money::format($c->amount))->all(),
            'total' => Money::format(bcadd((string) $r->total, (string) ($r->extras ?? '0'), 2)),
            'paid' => Money::format($r->paid),
            'pending' => bccomp($pending, '0', 2) > 0 ? Money::format($pending) : null,
            'notes' => $r->notes,
        ]);
    }
}
