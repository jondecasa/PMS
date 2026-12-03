<?php

namespace App\Modules\Reservations;

use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use Carbon\CarbonImmutable;

/**
 * Tarifa provisional: precio base por noche (el de la unidad o, si no tiene,
 * el de su tipología), +20 % viernes y sábado.
 * Se sustituirá por planes de tarifa, temporadas y restricciones.
 */
class Pricing
{
    public const WEEKEND_SURCHARGE = 1.2;

    public function quote(Unit|UnitType $unit, string $arrival, string $departure): string
    {
        $total = 0.0;
        $rate = (float) ($unit instanceof Unit ? $unit->rate() : $unit->base_rate);
        $night = CarbonImmutable::parse($arrival);
        $end = CarbonImmutable::parse($departure);

        while ($night->lt($end)) {
            $total += $night->isFriday() || $night->isSaturday() ? $rate * self::WEEKEND_SURCHARGE : $rate;
            $night = $night->addDay();
        }

        return number_format($total, 2, '.', '');
    }
}
