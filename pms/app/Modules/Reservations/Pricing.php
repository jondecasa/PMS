<?php

namespace App\Modules\Reservations;

use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Reservations\Models\DailyRate;
use Carbon\CarbonImmutable;

/**
 * Precio de una estancia, noche a noche:
 *
 *  1. El calendario de tarifas (DailyRate) de su tipología en su alojamiento.
 *  2. Si esa noche no tiene precio en el calendario, el precio por defecto:
 *     el de la unidad o, si no tiene, el de su tipología, +20 % viernes y sábado.
 *
 * Pendiente sobre el mismo calendario: restricciones (estancia mínima,
 * cierres a la llegada o la salida) y planes de tarifa derivados.
 */
class Pricing
{
    public const WEEKEND_SURCHARGE = 1.2;

    public function quote(Unit|UnitType $unit, string $arrival, string $departure): string
    {
        return number_format(array_sum($this->nightly($unit, $arrival, $departure)), 2, '.', '');
    }

    /**
     * Precio de cada noche de la estancia.
     *
     * @return array<string, float>  fecha (Y-m-d) => precio
     */
    public function nightly(Unit|UnitType $unit, string $arrival, string $departure): array
    {
        $rate = (float) ($unit instanceof Unit ? $unit->rate() : $unit->base_rate);
        $calendar = $unit instanceof Unit
            ? $this->calendar($unit->property_id, [$unit->unit_type_id], $arrival, $departure)[$unit->unit_type_id] ?? []
            : [];

        $out = [];
        $end = CarbonImmutable::parse($departure);
        for ($night = CarbonImmutable::parse($arrival); $night->lt($end); $night = $night->addDay()) {
            $day = $night->toDateString();
            $out[$day] = isset($calendar[$day]) ? (float) $calendar[$day] : self::defaultPrice($rate, $night);
        }

        return $out;
    }

    /** Precio de una noche que no está en el calendario. */
    public static function defaultPrice(float|string $rate, CarbonImmutable $night): float
    {
        $rate = (float) $rate;

        return round($night->isFriday() || $night->isSaturday() ? $rate * self::WEEKEND_SURCHARGE : $rate, 2);
    }

    /**
     * Precios del calendario de un alojamiento entre dos fechas ([from, to)).
     *
     * @param  array<int, string>  $unitTypeIds
     * @return array<string, array<string, string>>  tipología => fecha => precio
     */
    public function calendar(string $propertyId, array $unitTypeIds, string $from, string $to): array
    {
        $out = [];
        DailyRate::where('property_id', $propertyId)
            ->whereIn('unit_type_id', $unitTypeIds)
            ->where('date', '>=', $from)->where('date', '<', $to)
            ->get(['unit_type_id', 'date', 'price'])
            ->each(function (DailyRate $r) use (&$out) {
                $out[$r->unit_type_id][$r->date->toDateString()] = $r->price;
            });

        return $out;
    }
}
