<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Jobs\SendTravellerReport;
use App\Modules\Reservations\Models\Reservation;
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
    public function checkIn(Reservation $r, array $guests, ?string $amount): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw new UnitNotAvailable('Solo se puede hacer el check-in de una reserva confirmada.');
        }
        if ($r->arrival->isFuture()) {
            throw new UnitNotAvailable('La llegada es el '.$r->arrival->format('d/m').'.');
        }

        DB::transaction(function () use ($r, $guests, $amount) {
            $r->guests()->delete(); // si había datos del check-in online, se sustituyen por los revisados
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

            $r->forceFill([
                'status' => Reservation::CHECKED_IN,
                'checked_in_at' => now(),
                'signed_at' => now(),
                'paid' => bcadd((string) $r->paid, $amount ?? '0', 2),
                'ses_status' => 'queued',
            ])->save();
        });

        // Dentro del cliente activo: el trabajo lleva el cliente consigo.
        SendTravellerReport::dispatch($r->id);

        return $r->refresh();
    }

    public function checkOut(Reservation $r): Reservation
    {
        if ($r->status !== Reservation::CHECKED_IN) {
            throw new UnitNotAvailable('La reserva no está en casa.');
        }
        if (bccomp($this->balance($r), '0', 2) > 0) {
            throw new UnitNotAvailable('Quedan '.number_format((float) $this->balance($r), 2, ',', '.').' € pendientes: cóbralos antes de la salida.');
        }

        DB::transaction(function () use ($r) {
            $r->forceFill(['status' => Reservation::CHECKED_OUT, 'checked_out_at' => now()])->save();
            $r->unit()->update(['housekeeping_status' => 'dirty']);
        });

        return $r->refresh();
    }

    public function pay(Reservation $r, string $amount): Reservation
    {
        $r->forceFill(['paid' => bcadd((string) $r->paid, $amount, 2)])->save();

        return $r;
    }

    public function cancel(Reservation $r): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw new UnitNotAvailable('Solo se pueden cancelar reservas confirmadas.');
        }
        $r->forceFill(['status' => Reservation::CANCELLED])->save();

        return $r;
    }

    public function balance(Reservation $r): string
    {
        return bcsub((string) $r->total, (string) $r->paid, 2);
    }
}
