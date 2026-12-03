<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Reservations\Pricing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateReservation
{
    public function __construct(private Pricing $pricing) {}

    /**
     * @param  array{unit_id: string, arrival: string, departure: string, holder_name: string, holder_email?: ?string, holder_phone?: ?string, adults?: int, children?: int, channel?: string, channel_ref?: ?string, notes?: ?string, total?: ?string}  $data
     */
    public function handle(array $data): Reservation
    {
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

            return Reservation::create([
                'property_id' => $unit->property_id,
                'unit_id' => $unit->id,
                'code' => $this->newCode(),
                'arrival' => $data['arrival'],
                'departure' => $data['departure'],
                'status' => Reservation::CONFIRMED,
                'channel' => $data['channel'] ?? 'direct',
                'channel_ref' => $data['channel_ref'] ?? null,
                'holder_name' => $data['holder_name'],
                'holder_email' => $data['holder_email'] ?? null,
                'holder_phone' => $data['holder_phone'] ?? null,
                'adults' => $data['adults'] ?? 2,
                'children' => $data['children'] ?? 0,
                'total' => $data['total'] ?? $this->pricing->quote($unit, $data['arrival'], $data['departure']),
                'notes' => $data['notes'] ?? null,
            ]);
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
