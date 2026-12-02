<?php

namespace App\Modules\Reservations;

use App\Modules\Properties\Models\UnitType;
use Carbon\CarbonImmutable;

/**
 * Tarifa provisional: precio base por noche, +20 % viernes y sábado.
 * Se sustituirá por planes de tarifa, temporadas y restricciones.
 */
class Pricing
{
    public const WEEKEND_SURCHARGE = 1.2;

    public function quote(UnitType $type, string $arrival, string $departure): string
    {
        $total = 0.0;
        $rate = (float) $type->base_rate;
        $night = CarbonImmutable::parse($arrival);
        $end = CarbonImmutable::parse($departure);

        while ($night->lt($end)) {
            $total += $night->isFriday() || $night->isSaturday() ? $rate * self::WEEKEND_SURCHARGE : $rate;
            $night = $night->addDay();
        }

        return number_format($total, 2, '.', '');
    }
}
