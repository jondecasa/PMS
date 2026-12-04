<?php

namespace App\Modules\Cash;

use App\Models\User;
use App\Modules\Cash\Models\CashMovement;
use App\Modules\Cash\Models\CashShift;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * Caja por turno y usuario.
 *
 *  1. Apertura: el usuario abre su caja en un alojamiento con el fondo inicial.
 *  2. Turno: cada cobro que hace en ese alojamiento queda en su turno (con su
 *     forma de pago). Las entradas y salidas de efectivo que no son cobros se
 *     apuntan aparte.
 *  3. Cierre: cuenta el efectivo (billetes y monedas) y, si quiere, el total
 *     del datáfono. Efectivo esperado = fondo + cobros en efectivo + entradas
 *     − salidas; descuadre = contado − esperado. Lo cerrado queda fijo.
 */
class CashDrawer
{
    /** Turno abierto de un usuario en un alojamiento. */
    public function current(int|string $userId, string $propertyId): ?CashShift
    {
        return CashShift::where('user_id', $userId)->where('property_id', $propertyId)->whereNull('closed_at')->first();
    }

    public function open(Property $p, User $user, string $float): CashShift
    {
        return DB::transaction(function () use ($p, $user, $float) {
            // Serializa las aperturas del alojamiento: un solo turno abierto por usuario.
            Property::whereKey($p->id)->lockForUpdate()->first();
            if ($this->current($user->id, $p->id)) {
                throw new UnitNotAvailable(__('Ya tienes la caja abierta en :property.', ['property' => $p->name]));
            }

            return CashShift::create(['property_id' => $p->id, 'user_id' => $user->id, 'opened_at' => now(), 'opening_float' => $float]);
        });
    }

    /**
     * Cobro hecho ahora por un usuario: el turno al que va. Si el alojamiento
     * exige caja abierta para cobrar en efectivo y no la tiene, no se cobra.
     */
    public function shiftForPayment(string $propertyId, int|string|null $userId, string $method): ?string
    {
        $shift = $userId ? $this->current($userId, $propertyId) : null;
        if (! $shift && $userId && $method === 'cash' && Property::whereKey($propertyId)->value('require_cash_shift')) {
            throw new UnitNotAvailable(__('Abre tu caja antes de cobrar en efectivo (menú «Caja»).'));
        }

        return $shift?->id;
    }

    public function movement(CashShift $shift, string $amount, string $concept, int|string|null $userId): CashMovement
    {
        $this->assertOpen($shift);

        return CashMovement::create(['cash_shift_id' => $shift->id, 'property_id' => $shift->property_id, 'user_id' => $userId, 'amount' => $amount, 'concept' => trim($concept)]);
    }

    /**
     * Cifras del turno: totales por forma de pago, entradas y salidas y el
     * efectivo que debería haber.
     *
     * @return array{totals: array<string, string>, cash_in: string, cash_out: string, payments: string, expected_cash: string}
     */
    public function summary(CashShift $shift): array
    {
        $totals = Payment::where('cash_shift_id', $shift->id)->selectRaw('method, sum(amount) as total')->groupBy('method')->pluck('total', 'method')
            ->map(fn ($v) => number_format((float) $v, 2, '.', ''))->all();
        $in = (string) CashMovement::where('cash_shift_id', $shift->id)->where('amount', '>', 0)->sum('amount');
        $out = (string) CashMovement::where('cash_shift_id', $shift->id)->where('amount', '<', 0)->sum('amount');
        $cash = $totals['cash'] ?? '0';
        $expected = bcadd(bcadd(bcadd((string) $shift->opening_float, $cash, 2), $in, 2), $out, 2);

        return [
            'totals' => $totals,
            'cash_in' => number_format((float) $in, 2, '.', ''),
            'cash_out' => number_format((float) $out, 2, '.', ''),
            'payments' => number_format(array_sum(array_map('floatval', $totals)), 2, '.', ''),
            'expected_cash' => $expected,
        ];
    }

    /**
     * Cierra el turno con el efectivo contado: o el importe, o el desglose
     * por billetes y monedas (y entonces el importe sale de él).
     *
     * @param  array<string, int>|null  $detail  billete o moneda => unidades
     */
    public function close(CashShift $shift, ?string $counted, ?array $detail, ?string $countedCard, ?string $notes, User $closer): CashShift
    {
        return DB::transaction(function () use ($shift, $counted, $detail, $countedCard, $notes, $closer) {
            $s = CashShift::lockForUpdate()->findOrFail($shift->id);
            $this->assertOpen($s);
            if ($detail) {
                $detail = array_filter(array_intersect_key(array_map('intval', $detail), array_flip(CashShift::DENOMINATIONS)), fn ($n) => $n > 0);
                $counted = number_format(array_sum(array_map(fn ($d, $n) => (float) $d * $n, array_keys($detail), $detail)), 2, '.', '');
            }
            if ($counted === null) {
                throw new UnitNotAvailable(__('Indica el efectivo contado.'));
            }
            $sum = $this->summary($s);
            $s->forceFill([
                'closed_at' => now(), 'closed_by' => $closer->id,
                'expected_cash' => $sum['expected_cash'], 'counted_cash' => $counted,
                'difference' => bcsub($counted, $sum['expected_cash'], 2),
                'counted_card' => $countedCard, 'totals' => $sum['totals'], 'count_detail' => $detail ?: null,
                'notes' => $notes ? trim($notes) : null,
            ])->save();

            return $s;
        });
    }

    /** Fondo sugerido al abrir: lo que se contó al cerrar el último turno del alojamiento. */
    public function suggestedFloat(string $propertyId): string
    {
        return (string) (CashShift::where('property_id', $propertyId)->whereNotNull('closed_at')->latest('closed_at')->value('counted_cash') ?? '0.00');
    }

    private function assertOpen(CashShift $s): void
    {
        if (! $s->isOpen()) {
            throw new UnitNotAvailable(__('Ese turno de caja ya está cerrado.'));
        }
    }
}
