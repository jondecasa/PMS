<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * Cargos extra de la ficha. Cada cambio bloquea la reserva y recalcula su
 * total de extras en la misma transacción: el saldo siempre cuadra, aunque
 * dos personas carguen a la vez.
 */
class Folio
{
    /** Estados en los que la ficha está abierta. */
    public const OPEN = [Reservation::CONFIRMED, Reservation::CHECKED_IN];

    /**
     * @param  array{category: string, concept: string, quantity: string|int|float, unit_price: string|int|float, service_date?: ?string}  $data
     */
    public function addCharge(Reservation $reservation, array $data, ?int $userId): Charge
    {
        return DB::transaction(function () use ($reservation, $data, $userId) {
            $r = Reservation::lockForUpdate()->findOrFail($reservation->id);
            $this->assertOpen($r);

            $quantity = number_format((float) $data['quantity'], 2, '.', '');
            $unitPrice = number_format((float) $data['unit_price'], 2, '.', '');

            $charge = $r->charges()->create([
                'category' => $data['category'],
                'concept' => trim($data['concept']),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                // Redondeo a céntimos de la línea (no truncado): 1,5 × 2,35 = 3,53.
                'amount' => number_format(round((float) bcmul($quantity, $unitPrice, 4), 2), 2, '.', ''),
                'vat_rate' => Charge::CATEGORIES[$data['category']]['vat'],
                'service_date' => $data['service_date'] ?? today()->toDateString(),
                'created_by' => $userId,
            ]);

            $this->recalculate($r);

            return $charge;
        });
    }

    public function voidCharge(Charge $charge, string $reason, ?int $userId): Charge
    {
        return DB::transaction(function () use ($charge, $reason, $userId) {
            $r = Reservation::lockForUpdate()->findOrFail($charge->reservation_id);
            $this->assertOpen($r);

            $c = Charge::lockForUpdate()->findOrFail($charge->id);
            if ($c->voided_at) {
                throw new UnitNotAvailable(__('Ese cargo ya estaba anulado.'));
            }

            $c->forceFill(['voided_at' => now(), 'voided_by' => $userId, 'void_reason' => trim($reason)])->save();
            $this->recalculate($r);

            return $c;
        });
    }

    private function assertOpen(Reservation $r): void
    {
        if (! in_array($r->status, self::OPEN, true)) {
            throw new UnitNotAvailable(__('La ficha está cerrada: la reserva ya salió o está cancelada.'));
        }
        if ($r->invoice_id) {
            throw new UnitNotAvailable(__('La reserva ya está facturada: para cambiar la ficha, emite una rectificativa.'));
        }
    }

    private function recalculate(Reservation $r): void
    {
        $sum = Charge::where('reservation_id', $r->id)->active()->sum('amount');
        $r->forceFill(['extras' => number_format((float) $sum, 2, '.', '')])->save();
    }
}
