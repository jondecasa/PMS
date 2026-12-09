<?php

namespace App\Modules\Channels;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\RateEngine;
use App\Modules\Rates\Tariffs;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * Disponibilidad, precios y restricciones día a día (ARI) tal como se envían
 * a Channex. Las fechas son de noches: «date» es la noche que empieza ese día.
 */
class Ari
{
    public function __construct(private RateEngine $rates) {}

    /**
     * Unidades libres de cada tipología cada noche: las que no están en
     * mantenimiento menos las ocupadas por reservas confirmadas o en casa.
     *
     * @return array<string, array<string, int>> [unit_type_id => [date => libres]]
     */
    public function availability(Property $property, string $from, string $to): array
    {
        $units = Unit::where('property_id', $property->id)->get(['id', 'unit_type_id', 'maintenance']);
        $typeOf = $units->pluck('unit_type_id', 'id');
        $total = $units->where('maintenance', false)->countBy('unit_type_id');

        $busy = [];
        $end = CarbonImmutable::parse($to)->addDay()->toDateString();
        Reservation::where('property_id', $property->id)->whereIn('status', Reservation::OCCUPYING)
            ->between($from, $end)->get(['unit_id', 'arrival', 'departure'])
            ->each(function (Reservation $r) use (&$busy, $typeOf, $from, $to) {
                $type = $typeOf[$r->unit_id] ?? null;
                $d = CarbonImmutable::parse(max($r->arrival->toDateString(), $from));
                for (; $d->lt($r->departure) && $d->toDateString() <= $to; $d = $d->addDay()) {
                    $busy[$type][$d->toDateString()][$r->unit_id] = true; // una unidad cuenta una vez por noche
                }
            });

        $out = [];
        foreach ($units->pluck('unit_type_id')->unique() as $typeId) {
            for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
                $date = $d->toDateString();
                $out[$typeId][$date] = max(0, ($total[$typeId] ?? 0) - count($busy[$typeId][$date] ?? []));
            }
        }

        return $out;
    }

    /**
     * Precio por noche y restricciones de una tipología con un plan y una tarifa
     * (la base o la de un canal: cada rate plan de Channex lleva una). El precio es
     * el de la tipología (no el propio de cada unidad) para las personas que
     * incluye su tarifa.
     *
     * @return array<string, array{rate: string, min_stay: int, closed_to_arrival: bool, closed_to_departure: bool}>
     */
    public function rates(Property $property, UnitType $type, ?RatePlan $plan, string $from, string $to, string $tariff = Tariffs::BASE): array
    {
        $unit = (new Unit(['property_id' => $property->id, 'unit_type_id' => $type->id]))
            ->setRelation('unitType', $type)->setRelation('property', $property);
        $adults = $type->included_guests ?? $type->capacity;
        $end = CarbonImmutable::parse($to)->addDay()->toDateString();

        $prices = collect($this->rates->quote($unit, $from, $end, $adults, 0, $plan, $tariff)['nights'])->pluck('price', 'date');
        $restrictions = $this->rates->dailyRestrictions($property, $type->id, $from, $to);

        $out = [];
        foreach ($restrictions as $date => $r) {
            $out[$date] = ['rate' => (string) $prices[$date]] + $r;
        }

        return $out;
    }

    /**
     * Junta días seguidos con los mismos valores en un rango (Channex admite
     * date_from/date_to): 365 días de precio fijo son un solo envío.
     *
     * @param  array<string, mixed>  $byDate  [date => valor o array de valores]
     * @return array<int, array{date_from: string, date_to: string, value: mixed}>
     */
    public static function ranges(array $byDate): array
    {
        $out = [];
        $prevDate = null;
        foreach ($byDate as $date => $value) {
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['value'] === $value
                && CarbonImmutable::parse($prevDate)->addDay()->toDateString() === $date) {
                $out[$last]['date_to'] = $date;
            } else {
                $out[] = ['date_from' => $date, 'date_to' => $date, 'value' => $value];
            }
            $prevDate = $date;
        }

        return $out;
    }
}
