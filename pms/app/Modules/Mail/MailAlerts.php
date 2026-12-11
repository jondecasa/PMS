<?php

namespace App\Modules\Mail;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\Mail\Models\MailAlert;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Surveys\Models\Survey;

/**
 * Avisos por email al equipo de un alojamiento. Cada uno se activa y lleva
 * sus destinatarios; salen desde la cuenta de correo del alojamiento si la
 * tiene. Un fallo al avisar nunca impide la operación que lo provoca.
 */
class MailAlerts
{
    public const KINDS = [
        'new_reservation' => 'Reserva nueva',
        'cancellation' => 'Cancelación',
        'guest_reply' => 'Email de un huésped',
        'online_checkin' => 'Check-in online completado',
        'low_survey' => 'Encuesta con nota baja',
    ];

    /** Nota media por debajo de la cual una encuesta avisa. */
    public const LOW_SCORE = 3;

    public function __construct(private PropertyMailer $mailer) {}

    public function rule(string $propertyId, string $kind): MailAlert
    {
        return MailAlert::where('property_id', $propertyId)->where('kind', $kind)->first()
            ?? new MailAlert(['property_id' => $propertyId, 'kind' => $kind, 'enabled' => false, 'recipients' => '']);
    }

    public function newReservation(Reservation $r): void
    {
        $this->reservation($r, 'new_reservation', __('Reserva nueva :code · :holder', ['code' => $r->code, 'holder' => $r->holder_name]));
    }

    public function cancellation(Reservation $r): void
    {
        $this->reservation($r, 'cancellation', __('Cancelada :code · :holder', ['code' => $r->code, 'holder' => $r->holder_name]));
    }

    public function onlineCheckin(Reservation $r): void
    {
        $this->reservation($r, 'online_checkin', __('Check-in online de :holder (:code)', ['code' => $r->code, 'holder' => $r->holder_name]),
            $r->eta ? __('Llega entre las :eta.', ['eta' => $r->eta]) : null);
    }

    public function guestReply(MailMessage $m, Reservation $r): void
    {
        $this->reservation($r, 'guest_reply', __('Email de :holder: :subject', ['holder' => $m->from_name ?: $m->from_email, 'subject' => $m->subject ?: '—']),
            mb_substr(trim((string) $m->body), 0, 1500));
    }

    public function lowSurvey(Survey $s): void
    {
        if ($s->score === null || (float) $s->score >= self::LOW_SCORE) {
            return;
        }
        $r = $s->reservation()->first();
        if ($r) {
            $this->reservation($r, 'low_survey', __('Encuesta con :score/5 de :holder', ['score' => number_format((float) $s->score, 1, ',', ''), 'holder' => $r->holder_name]),
                $s->comment ? __('Comentario: :comment', ['comment' => $s->comment]) : null);
        }
    }

    /** Envía un aviso con los datos de la reserva. */
    private function reservation(Reservation $r, string $kind, string $subject, ?string $extra = null): void
    {
        if (GuestEmails::isMuted()) {
            return; // p. ej. al regenerar la demo
        }
        $rule = $this->rule($r->property_id, $kind);
        $to = $rule->addresses();
        if (! $rule->enabled || ! $to) {
            return;
        }
        $r->loadMissing('property', 'unit');
        $body = implode("\n", array_filter([
            $extra ? $extra."\n" : null,
            __('Reserva: :code', ['code' => $r->code]),
            __('Titular: :holder', ['holder' => $r->holder_name]).($r->holder_email ? " · {$r->holder_email}" : ''),
            __('Fechas: :arrival → :departure (:n noches)', ['arrival' => $r->arrival->format('d/m/Y'), 'departure' => $r->departure->format('d/m/Y'), 'n' => $r->nights()]),
            __('Unidad: :unit', ['unit' => $r->unit?->name ?? '—']),
            __('Canal: :channel', ['channel' => $r->channel]),
            '',
            url('/planning?reservation='.$r->id),
        ], fn ($l) => $l !== null));

        try {
            $this->mailer->send($r->property_id, $to, new GuestMessageMail($subject, $body, $r->property->name));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Destinatarios propuestos: el email de la cuenta o el de respuestas del alojamiento. */
    public static function suggested(Property $p): string
    {
        return (string) (\App\Modules\Mail\Models\MailAccount::where('property_id', $p->id)->value('email') ?? $p->reply_to ?? '');
    }
}
