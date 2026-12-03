<?php

namespace App\Modules\Rates;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Rates\Models\DailyRate;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RateSeason;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Precio de una estancia, noche a noche:
 *
 *   0. Calendario: si la tipología tiene precio fijado para esa fecha
 *      (DailyRate), ese es el precio de la noche y no se aplican 1 a 3.
 *   1. Precio base: el de la unidad o, si no tiene, el de su tipología.
 *   2. Temporada: si una cubre la noche, su precio fijo o su % sobre la base.
 *      Si coinciden varias, manda la de la tipología y, entre iguales, la más
 *      corta (un puente dentro del verano gana al verano).
 *   3. Fin de semana: viernes y sábado, el % del alojamiento (por defecto +20 %).
 *   4. Personas de más: por encima de las incluidas en la tipología, su
 *      suplemento por adulto o niño y noche.
 *   5. Plan de tarifa: su % sobre todo lo anterior y su suplemento por persona.
 *
 * Restricciones de las temporadas: estancia mínima y cerrado a llegadas (según
 * la fecha de llegada) y cerrado a salidas (según la de salida).
 */
class RateEngine
{
    /**
     * @return array{total: string, nights: array<int, array{date: string, price: string, season: string|null, source: string}>, violations: array<int, string>, plan_id: string|null}
     */
    public function quote(Unit $unit, string $arrival, string $departure, int $adults = 2, int $children = 0, ?RatePlan $plan = null): array
    {
        $unit->loadMissing('unitType', 'property');
        $property = $unit->property;
        $type = $unit->unitType;
        $seasons = $this->seasons($property, $unit->unit_type_id, $arrival, $departure);
        $weekend = 1 + (float) ($property->weekend_percent ?? 20) / 100;
        $calendar = $this->calendar($property->id, [$unit->unit_type_id], $arrival, $departure)[$unit->unit_type_id] ?? [];
        $extras = $this->extraGuests($type->included_guests, $adults, $children, (float) $type->extra_adult, (float) $type->extra_child);

        $nights = [];
        $total = 0.0;
        for ($night = CarbonImmutable::parse($arrival); $night->lt(CarbonImmutable::parse($departure)); $night = $night->addDay()) {
            $date = $night->toDateString();
            $season = $this->pick($seasons, $date);

            if (isset($calendar[$date])) {
                $price = (float) $calendar[$date];
                $source = 'calendar';
            } else {
                $price = (float) $unit->rate();
                $source = $season ? 'season' : 'base';
                if ($season?->price !== null) {
                    $price = (float) $season->price;
                } elseif ($season?->percent !== null) {
                    $price *= 1 + (float) $season->percent / 100;
                }
                if ($night->isFriday() || $night->isSaturday()) {
                    $price *= $weekend;
                }
            }
            $price += $extras;
            if ($plan) {
                $price = $price * (1 + (float) $plan->percent / 100) + (float) $plan->per_guest * ($adults + $children);
            }
            $price = round(max(0, $price), 2);

            $nights[] = ['date' => $date, 'price' => number_format($price, 2, '.', ''), 'season' => $season?->name, 'source' => $source];
            $total += $price;
        }

        return [
            'total' => number_format(round($total, 2), 2, '.', ''),
            'nights' => $nights,
            'violations' => $this->violations($seasons, $arrival, $departure, count($nights)),
            'plan_id' => $plan?->id,
        ];
    }

    /**
     * Precios fijados en el calendario de un alojamiento entre dos fechas ([from, to)).
     *
     * @param  array<int, string>  $unitTypeIds
     * @return array<string, array<string, string>>  tipología => fecha => precio
     */
    public function calendar(string $propertyId, array $unitTypeIds, string $from, string $to): array
    {
        $out = [];
        DailyRate::where('property_id', $propertyId)
            ->whereIn('unit_type_id', $unitTypeIds)
            ->whereDate('date', '>=', $from)->whereDate('date', '<', $to)
            ->get(['unit_type_id', 'date', 'price'])
            ->each(function (DailyRate $r) use (&$out) {
                $out[$r->unit_type_id][$r->date->toDateString()] = (string) $r->price;
            });

        return $out;
    }

    /** Planes que se pueden elegir en un alojamiento (el de por defecto, primero). */
    public function plans(string $propertyId): Collection
    {
        return RatePlan::where('property_id', $propertyId)->where('active', true)
            ->orderByDesc('is_default')->orderBy('sort')->orderBy('name')->get();
    }

    /**
     * Plan con el que se reserva: el pedido (si es de ese alojamiento y está
     * activo) o, si no se pide, el de por defecto. Null = sin planes.
     */
    public function resolvePlan(string $propertyId, ?string $planId): ?RatePlan
    {
        $plans = $this->plans($propertyId);
        if ($planId) {
            return $plans->firstWhere('id', $planId)
                ?? throw new \InvalidArgumentException(__('Ese plan de tarifa no existe o no está activo en este alojamiento.'));
        }

        return $plans->firstWhere('is_default', true) ?? $plans->first();
    }

    /**
     * Restricciones de cada día de un rango (para el channel manager), con la
     * misma lógica que violations(): estancia mínima y cerrado a llegadas según
     * el día de llegada; cerrado a salidas según el de salida.
     *
     * @return array<string, array{min_stay: int, closed_to_arrival: bool, closed_to_departure: bool}>
     */
    public function dailyRestrictions(Property $property, string $unitTypeId, string $from, string $to): array
    {
        $seasons = $this->seasons($property, $unitTypeId, $from, $to);
        $out = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $date = $d->toDateString();
            $on = $seasons->filter(fn (RateSeason $s) => $s->covers($date));
            $out[$date] = [
                'min_stay' => max(1, (int) $on->max('min_stay')),
                'closed_to_arrival' => $on->contains('closed_to_arrival', true),
                'closed_to_departure' => $on->contains('closed_to_departure', true),
            ];
        }

        return $out;
    }

    /** Temporadas que pueden afectar a la estancia (por noches o por la fecha de salida). */
    private function seasons(Property $property, ?string $unitTypeId, string $arrival, string $departure): Collection
    {
        return RateSeason::where('property_id', $property->id)
            ->where(fn ($q) => $q->whereNull('unit_type_id')->orWhere('unit_type_id', $unitTypeId))
            ->whereDate('starts_on', '<=', $departure)
            ->whereDate('ends_on', '>=', $arrival)
            ->get();
    }

    /** La temporada que manda en una fecha: la de la tipología y, si empatan, la más corta. */
    private function pick(Collection $seasons, string $date): ?RateSeason
    {
        return $seasons->filter(fn (RateSeason $s) => $s->covers($date))
            ->sortBy([
                fn ($a, $b) => ($a->unit_type_id === null) <=> ($b->unit_type_id === null),
                fn ($a, $b) => $a->length() <=> $b->length(),
                fn ($a, $b) => $b->created_at <=> $a->created_at,
            ])->first();
    }

    /** @return array<int, string> */
    private function violations(Collection $seasons, string $arrival, string $departure, int $nights): array
    {
        $out = [];
        $onArrival = $seasons->filter(fn (RateSeason $s) => $s->covers($arrival));
        $minStay = (int) $onArrival->max('min_stay');
        if ($minStay > $nights) {
            $out[] = __('Estancia mínima de :n noches si se llega el :date.', ['n' => $minStay, 'date' => CarbonImmutable::parse($arrival)->format('d/m')]);
        }
        if ($s = $onArrival->firstWhere('closed_to_arrival', true)) {
            $out[] = __('No se admiten llegadas el :date (:season).', ['date' => CarbonImmutable::parse($arrival)->format('d/m'), 'season' => $s->name]);
        }
        if ($s = $seasons->first(fn (RateSeason $s) => $s->closed_to_departure && $s->covers($departure))) {
            $out[] = __('No se admiten salidas el :date (:season).', ['date' => CarbonImmutable::parse($departure)->format('d/m'), 'season' => $s->name]);
        }

        return $out;
    }

    /** Suplemento por noche de las personas que superan las incluidas (primero cuentan los adultos). */
    private function extraGuests(?int $included, int $adults, int $children, float $perAdult, float $perChild): float
    {
        if ($included === null) {
            return 0.0;
        }
        $extraAdults = max(0, $adults - $included);
        $extraChildren = max(0, $children - max(0, $included - $adults));

        return $extraAdults * $perAdult + $extraChildren * $perChild;
    }
}
