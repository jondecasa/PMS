<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Billing\BillingStanding;
use App\Modules\Customers\Customers;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Rates\RateEngine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateReservation
{
    public function __construct(private RateEngine $rates, private Customers $customers) {}

    /**
     * @param  array{unit_id: string, arrival: string, departure: string, holder_name: string, holder_email?: ?string, holder_phone?: ?string, adults?: int, children?: int, channel?: string, channel_ref?: ?string, notes?: ?string, total?: ?string, rate_plan_id?: ?string, override_restrictions?: bool, customer_id?: ?string, discount_percent?: ?float, promo_code?: ?string, loyalty_level?: ?string}  $data
     */
    public function handle(array $data): Reservation
    {
        // Impago de la suscripción: sin reservas nuevas. Solo entran las que importa el channel
        // manager (el huésped ya la tiene confirmada en la OTA); a mano, ninguna, sea del canal que sea.
        if (empty($data['from_channel'])) {
            app(BillingStanding::class)->ensureCanBook();
        }

        return $this->guardOverlap(fn () => DB::transaction(function () use ($data) {
            // Bloquea la unidad: dos altas simultáneas se ejecutan en serie.
            // La consulta ya va filtrada por cliente: una unidad ajena "no existe".
            $unit = Unit::with('unitType')->lockForUpdate()->findOrFail($data['unit_id']);
            $this->assertBookable($unit);

            $guests = ($data['adults'] ?? 2) + ($data['children'] ?? 0);
            if ($guests > $unit->unitType->capacity) {
                throw new UnitNotAvailable(__(':name admite como máximo :capacity personas.', ['name' => $unit->name, 'capacity' => $unit->unitType->capacity]));
            }

            $this->assertFree($unit, $data['arrival'], $data['departure']);

            // Precio noche a noche con el plan elegido (o el de por defecto). Las reservas
            // que llegan con su total (canales) lo conservan y no se les aplican restricciones.
            try {
                $plan = $this->rates->resolvePlan($unit->property_id, $data['rate_plan_id'] ?? null);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['rate_plan_id' => $e->getMessage()]);
            }
            $quote = $this->rates->quote($unit, $data['arrival'], $data['departure'], $data['adults'] ?? 2, $data['children'] ?? 0, $plan, $data['channel'] ?? null);
            // Código promocional del motor de reservas: el % sale de cada noche.
            if (! empty($data['discount_percent'])) {
                $factor = 1 - (float) $data['discount_percent'] / 100;
                $quote['nights'] = array_map(fn ($n) => [...$n, 'price' => number_format(round((float) $n['price'] * $factor, 2), 2, '.', '')], $quote['nights']);
                $quote['total'] = number_format(array_sum(array_map(fn ($n) => (float) $n['price'], $quote['nights'])), 2, '.', '');
            }
            if (! isset($data['total']) && $quote['violations'] && empty($data['override_restrictions'])) {
                throw ValidationException::withMessages(['restrictions' => implode(' ', $quote['violations'])]);
            }

            $r = Reservation::create([
                'property_id' => $unit->property_id,
                'unit_id' => $unit->id,
                'code' => $this->newCode(),
                'arrival' => $data['arrival'],
                'departure' => $data['departure'],
                'status' => $data['status'] ?? Reservation::CONFIRMED,
                'hold_expires_at' => $data['hold_expires_at'] ?? null,
                'channel' => $data['channel'] ?? 'direct',
                'channel_ref' => $data['channel_ref'] ?? null,
                'holder_name' => $data['holder_name'],
                'holder_email' => $data['holder_email'] ?? null,
                'holder_phone' => $data['holder_phone'] ?? null,
                'adults' => $data['adults'] ?? 2,
                'children' => $data['children'] ?? 0,
                'total' => $data['total'] ?? $quote['total'],
                'rate_plan_id' => $plan?->id,
                'nightly' => isset($data['total']) ? null : $quote['nights'],
                'notes' => $data['notes'] ?? null,
                'locale' => $data['locale'] ?? null,
                'promo_code' => $data['promo_code'] ?? null,
                'loyalty_level' => $data['loyalty_level'] ?? null,
            ]);
            // Ficha de cliente: la elegida en recepción o la que se reconozca por email o teléfono.
            $this->customers->link($r, $data['customer_id'] ?? null);

            return $r;
        }));
    }

    /** Una unidad en mantenimiento no admite reservas nuevas (ni que se muevan a ella). */
    public function assertBookable(Unit $unit): void
    {
        if ($unit->maintenance) {
            throw new UnitNotAvailable(trim(__(':name está en mantenimiento y no admite reservas.', ['name' => $unit->name]).' '.$unit->maintenance_reason));
        }
    }

    public function assertFree(Unit $unit, string $arrival, string $departure, ?string $ignoreId = null): void
    {
        $clash = Reservation::overlapping($unit->id, $arrival, $departure)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->first();

        if ($clash) {
            throw new UnitNotAvailable(__(':unit está ocupada por :holder del :from al :to.', [
                'unit' => $unit->name, 'holder' => $clash->holder_name, 'from' => $clash->arrival->format('d/m'), 'to' => $clash->departure->format('d/m'),
            ]));
        }
    }

    /** La restricción de exclusión de PostgreSQL es la última barrera contra el overbooking. */
    public function guardOverlap(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if ($e->getCode() === '23P01') {
                throw new UnitNotAvailable(__('La unidad acaba de ocuparse con otra reserva.'));
            }
            throw $e;
        }
    }

    private function newCode(): string
    {
        do {
            $code = 'R-'.strtoupper(Str::random(6));
        } while (Reservation::where('code', $code)->exists());

        return $code;
    }
}
