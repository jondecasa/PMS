<?php

namespace App\Modules\Reservations;

use App\Modules\Properties\Models\Unit;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\RateEngine;

/**
 * Precio de una estancia en una unidad. El cálculo (temporadas, fin de semana,
 * personas extra, plan de tarifa) está en RateEngine.
 */
class Pricing
{
    public function __construct(private RateEngine $engine) {}

    public function quote(Unit $unit, string $arrival, string $departure, int $adults = 2, int $children = 0, ?RatePlan $plan = null): string
    {
        return $this->engine->quote($unit, $arrival, $departure, $adults, $children, $plan)['total'];
    }
}
