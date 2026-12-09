<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Products\Models\Product;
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
     * @param  array{category: string, concept: string, quantity: string|int|float, unit_price: string|int|float, service_date?: ?string, product_id?: ?string}  $data
     */
    public function addCharge(Reservation $reservation, array $data, ?int $userId): Charge
    {
        return DB::transaction(function () use ($reservation, $data, $userId) {
            $r = Reservation::lockForUpdate()->findOrFail($reservation->id);
            $this->assertOpen($r);
            $charge = $this->insert($r, $data, $userId);
            $this->recalculate($r);

            return $charge;
        });
    }

    /**
     * Carga un producto del catálogo. La cantidad, si no se indica, es la que
     * le toca a la estancia (1, las noches o las noches por persona).
     */
    public function addProduct(Reservation $reservation, Product $product, ?float $quantity, ?int $userId): Charge
    {
        if ($product->property_id !== $reservation->property_id) {
            throw new UnitNotAvailable(__('Ese producto es de otro alojamiento.'));
        }

        return $this->addCharge($reservation, [
            'category' => $product->category, 'concept' => $product->name, 'product_id' => $product->id,
            'quantity' => $quantity ?? $product->quantityForReservation($reservation), 'unit_price' => (string) $product->price,
        ], $userId);
    }

    /**
     * Extras elegidos en el motor de reservas: se cargan al crear la reserva,
     * aún pendiente de pago (por eso no se exige la ficha abierta). Va dentro
     * de la transacción de la reserva.
     *
     * @param  iterable<Product>  $products
     */
    /** @param  array<string, int>  $quantities  producto => unidades elegidas (los de por unidad) */
    public function addBookingExtras(Reservation $r, iterable $products, array $quantities = []): void
    {
        foreach ($products as $p) {
            $this->insert($r, [
                'category' => $p->category, 'concept' => $p->name, 'product_id' => $p->id,
                'quantity' => $p->quantityForBooking($r, isset($quantities[$p->id]) ? (int) $quantities[$p->id] : null), 'unit_price' => (string) $p->price,
                'service_date' => $r->arrival->toDateString(),
            ], null);
        }
        $this->recalculate($r);
    }

    /** @param  array<string, mixed>  $data */
    private function insert(Reservation $r, array $data, ?int $userId): Charge
    {
        $quantity = number_format((float) $data['quantity'], 2, '.', '');
        $unitPrice = number_format((float) $data['unit_price'], 2, '.', '');

        return $r->charges()->create([
            'product_id' => $data['product_id'] ?? null,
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
            if ($c->invoice_id) {
                throw new UnitNotAvailable(__('Ese cargo ya está facturado: para anularlo, rectifica su factura.'));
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
