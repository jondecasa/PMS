<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Jobs\SendTravellerReport;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Reservations\Models\Payment;
use Illuminate\Support\Facades\DB;

/** Operaciones de recepción sobre una reserva: entrada, salida, cobro y cancelación. */
class FrontDesk
{
    /**
     * Check-in: registra a los huéspedes (documentos cifrados), la firma y el
     * cobro, y encola el parte de viajeros para SES.Hospedajes.
     *
     * @param  array<int, array<string, mixed>>  $guests
     */
    public function checkIn(Reservation $r, array $guests, ?string $amount, string $method = 'cash'): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw new UnitNotAvailable(__('Solo se puede hacer el check-in de una reserva confirmada.'));
        }
        if ($r->arrival->isFuture()) {
            throw new UnitNotAvailable(__('La llegada es el :date.', ['date' => $r->arrival->format('d/m')]));
        }

        DB::transaction(function () use ($r, $guests, $amount, $method) {
            // Si había datos del check-in online, se sustituyen por los revisados en recepción.
            $this->storeGuests($r, $guests);

            $r->forceFill([
                'status' => Reservation::CHECKED_IN,
                'checked_in_at' => now(),
                'signed_at' => now(),
                'ses_status' => 'queued',
            ])->save();
            $this->pay($r, number_format((float) ($amount ?? 0), 2, '.', ''), $method);
        });

        // Dentro del cliente activo: el trabajo lleva el cliente consigo.
        SendTravellerReport::dispatch($r->id);

        return $r->refresh();
    }

    /**
     * Sustituye los huéspedes registrados de una reserva. Documento y fecha de
     * nacimiento quedan cifrados con la clave del cliente (cast TenantEncrypted).
     *
     * @param  array<int, array<string, mixed>>  $guests
     */
    public function storeGuests(Reservation $r, array $guests): void
    {
        $r->guests()->delete();
        foreach (array_values($guests) as $i => $g) {
            $r->guests()->create([
                'is_holder' => $i === 0,
                'first_name' => $g['first_name'],
                'last_name' => $g['last_name'],
                'document_type' => $g['document_type'],
                'document_number' => $g['document_number'],
                'birth_date' => $g['birth_date'],
                'document_issued_at' => $g['document_issued_at'] ?? null,
                'nationality' => strtoupper($g['nationality']),
                'sex' => $g['sex'] ?? null,
            ]);
        }
    }

    /** Reglas de validación de los huéspedes, compartidas por recepción y check-in online. */
    public static function guestRules(): array
    {
        return [
            'guests' => ['required', 'array', 'min:1', 'max:20'],
            'guests.*.first_name' => ['required', 'string', 'max:80'],
            'guests.*.last_name' => ['required', 'string', 'max:120'],
            'guests.*.document_type' => ['required', 'in:DNI,NIE,PASAPORTE'],
            'guests.*.document_number' => ['required', 'string', 'max:20'],
            'guests.*.nationality' => ['required', 'string', 'size:2'],
            'guests.*.birth_date' => ['required', 'date_format:Y-m-d', 'before:today'],
            'guests.*.document_issued_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'guests.*.sex' => ['nullable', 'in:M,F,X'],
        ];
    }

    public function checkOut(Reservation $r): Reservation
    {
        if ($r->status !== Reservation::CHECKED_IN) {
            throw new UnitNotAvailable(__('La reserva no está en casa.'));
        }
        if (bccomp($this->balance($r), '0', 2) > 0) {
            throw new UnitNotAvailable(__('Quedan :amount pendientes: cóbralos antes de la salida.', ['amount' => \App\Support\Money::format($this->balance($r))]));
        }

        DB::transaction(function () use ($r) {
            $r->forceFill(['status' => Reservation::CHECKED_OUT, 'checked_out_at' => now()])->save();
            app(\App\Modules\Housekeeping\Housekeeping::class)->set($r->unit, 'dirty', auth()->user(), 'checkout');
        });

        return $r->refresh();
    }

    /**
     * Apunta un cobro (o, en negativo, una devolución): suma a lo pagado y queda
     * en la caja con su forma de pago y quién lo hizo.
     */
    public function pay(Reservation $r, string $amount, string $method = 'cash', ?string $guestPaymentId = null, ?string $note = null): Reservation
    {
        if (bccomp($amount, '0', 2) === 0) {
            return $r;
        }
        DB::transaction(function () use ($r, $amount, $method, $guestPaymentId, $note) {
            $r->forceFill(['paid' => bcadd((string) $r->paid, $amount, 2)])->save();
            Payment::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'amount' => $amount, 'method' => $method,
                'guest_payment_id' => $guestPaymentId, 'user_id' => auth()->id(), 'note' => $note, 'paid_at' => now(),
            ]);
        });

        return $r;
    }

    public function cancel(Reservation $r): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw new UnitNotAvailable(__('Solo se pueden cancelar reservas confirmadas.'));
        }
        $r->forceFill(['status' => Reservation::CANCELLED])->save();

        return $r;
    }

    /** Pendiente de cobro: alojamiento + extras no anulados − pagado. */
    public function balance(Reservation $r): string
    {
        return bcsub(bcadd((string) $r->total, (string) ($r->extras ?? '0'), 2), (string) $r->paid, 2);
    }
}
