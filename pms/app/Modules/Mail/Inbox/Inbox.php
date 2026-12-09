<?php

namespace App\Modules\Mail\Inbox;

use App\Modules\Customers\Models\Customer;
use App\Modules\Mail\MailAlerts;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Reservations\Models\Reservation;

/**
 * Buzón de entrada del alojamiento: descarga los emails nuevos y enlaza cada
 * uno a su cliente y a su reserva por el remitente (la estancia en curso o la
 * próxima; si no, la última). Avisa al equipo si escribe un huésped.
 */
class Inbox
{
    public function __construct(private InboxReader $reader, private MailAlerts $alerts) {}

    /** @return int mensajes nuevos guardados */
    public function sync(MailAccount $account): int
    {
        if (! $account->imap_enabled || ! $account->imap_host) {
            return 0;
        }
        try {
            $messages = $this->reader->fetch($account, $account->imap_last_uid);
        } catch (\Throwable $e) {
            $account->forceFill(['imap_checked_at' => now(), 'imap_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return 0;
        }

        $new = 0;
        $last = $account->imap_last_uid;
        foreach ($messages as $m) {
            $last = max((int) $last, (int) $m['uid']);
            // El propio buzón (copias, avisos) no cuenta como mensaje de huésped.
            if (! $m['from_email'] || strcasecmp($m['from_email'], $account->email) === 0) {
                continue;
            }
            $exists = MailMessage::where('property_id', $account->property_id)->where('message_id', mb_substr($m['message_id'], 0, 255))->exists();
            if ($exists) {
                continue;
            }
            $reservation = $this->reservationFor($account->property_id, $m['from_email']);
            $msg = MailMessage::create([
                'property_id' => $account->property_id,
                'message_id' => mb_substr($m['message_id'], 0, 255),
                'from_email' => mb_substr($m['from_email'], 0, 190),
                'from_name' => $m['from_name'] ? mb_substr($m['from_name'], 0, 190) : null,
                'subject' => $m['subject'] ? mb_substr($m['subject'], 0, 255) : null,
                'body' => $m['body'] ? mb_substr($m['body'], 0, 20000) : null,
                'received_at' => $m['date'],
                'reservation_id' => $reservation?->id,
                'customer_id' => $reservation?->customer_id ?? Customer::where('email', $m['from_email'])->value('id'),
            ]);
            $new++;
            if ($reservation) {
                $this->alerts->guestReply($msg, $reservation);
            }
        }
        $account->forceFill(['imap_last_uid' => $last, 'imap_checked_at' => now(), 'imap_error' => null])->save();

        return $new;
    }

    /** Reserva del remitente en el alojamiento: en curso o próxima; si no, la más reciente. */
    public function reservationFor(string $propertyId, string $email): ?Reservation
    {
        $q = fn () => Reservation::where('property_id', $propertyId)->whereRaw('lower(holder_email) = ?', [strtolower($email)]);

        return $q()->where('departure', '>=', today()->toDateString())->whereNotIn('status', [Reservation::CANCELLED, Reservation::NO_SHOW])->orderBy('arrival')->first()
            ?? $q()->orderByDesc('arrival')->first();
    }
}
