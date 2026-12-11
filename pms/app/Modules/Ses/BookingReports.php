<?php

namespace App\Modules\Ses;

use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\Jobs\SendSesCommunication;
use App\Modules\Ses\Models\SesCommunication;

/**
 * Mantiene al día lo que SES.Hospedajes sabe de cada reserva (RD 933/2021:
 * comunicar las reservas y sus anulaciones en 24 h).
 *
 *  - Al crear una reserva, se da de alta (RH).
 *  - Si cambian las fechas, las personas o el titular, se anula la
 *    comunicación anterior y se envía otra con los datos nuevos.
 *  - Si se cancela, se anula.
 *
 * Cada sociedad elige qué reservas comunica (ses_bookings): ninguna, solo las
 * directas (las de Booking.com, Airbnb… las comunica la plataforma) o todas.
 */
class BookingReports
{
    /** Ajuste de la sociedad: qué reservas se comunican. */
    public const MODES = ['off', 'direct', 'all'];

    public function __construct(private BookingReport $report) {}

    public function applies(Reservation $r): bool
    {
        $r->loadMissing('property.legalEntity');

        return match ($r->property->legalEntity?->ses_bookings ?? 'direct') {
            'all' => true,
            'direct' => in_array($r->channel, Reservation::OWN_CHANNELS, true),
            default => false,
        };
    }

    /** Pone al día las comunicaciones de una reserva tras crearla o cambiarla. */
    public function sync(Reservation $r): void
    {
        $current = $this->current($r);

        if ($r->status === Reservation::CANCELLED) {
            if ($current) {
                $this->void($current);
            }

            return;
        }
        // Las reservas ya pasadas (importadas o de demostración) no se comunican.
        if (! $current && ($r->departure->lt(today()) || ! $this->applies($r))) {
            return;
        }

        $fingerprint = $this->report->fingerprint($r);
        if ($current && $current->fingerprint === $fingerprint) {
            return;
        }
        if ($current) {
            $this->void($current);
        }

        $this->dispatch(SesCommunication::create([
            'reservation_id' => $r->id,
            'type' => 'RH',
            'operation' => SesCommunication::ALTA,
            'fingerprint' => $fingerprint,
        ]));
    }

    /** El alta vigente de la reserva (la que la representa ante el Ministerio). */
    public function current(Reservation $r): ?SesCommunication
    {
        return SesCommunication::where('reservation_id', $r->id)
            ->where('operation', SesCommunication::ALTA)
            ->whereNull('voided_at')
            ->whereNotIn('status', ['cancelled', 'discarded'])
            ->latest()->first();
    }

    /**
     * Un alta que ya no vale: si el Ministerio la aceptó, se anula; si aún no
     * se ha enviado, se descarta; si está pendiente de respuesta, se anula en
     * cuanto llegue el código (lo hace la consulta del lote).
     */
    public function void(SesCommunication $alta): void
    {
        $alta->voided_at = now();
        if (in_array($alta->status, ['queued', 'failed'], true)) {
            $alta->status = 'discarded';
        }
        $alta->save();

        if ($alta->status === 'sent' && $alta->reference) {
            $this->annul($alta);
        }
    }

    /** Envía la anulación de un alta aceptada (una sola vez). */
    public function annul(SesCommunication $alta): void
    {
        $pending = SesCommunication::where('cancels_id', $alta->id)->whereIn('status', ['queued', 'submitted', 'sent'])->exists();
        if ($pending) {
            return;
        }

        $this->dispatch(SesCommunication::create([
            'reservation_id' => $alta->reservation_id,
            'type' => $alta->type,
            'operation' => SesCommunication::ANULACION,
            'cancels_id' => $alta->id,
        ]));
    }

    /** Vuelve a intentar una comunicación que falló (con los datos de ahora). */
    public function retry(SesCommunication $c): void
    {
        if ($c->status !== 'failed') {
            return;
        }
        if ($c->operation === SesCommunication::ALTA) {
            $c->fingerprint = $this->report->fingerprint($c->reservation);
        }
        $c->forceFill(['status' => 'queued', 'error' => null, 'lot' => null])->save();
        $this->dispatch($c);
    }

    private function dispatch(SesCommunication $c): void
    {
        SendSesCommunication::dispatch($c->id);
    }
}
