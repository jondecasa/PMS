<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Billing\PriceList;
use Inertia\Inertia;
use Inertia\Response;

/** Página pública de precios (dominio central). Usa la misma tarifa que se cobra. */
class PricingController extends Controller
{
    public function __invoke(): Response
    {
        $list = PriceList::current();

        return Inertia::render('Pricing', [
            'price_list' => $list->toArray(),
            'examples' => collect([5, 10, 20, 40, 80, 150])->map(fn ($n) => [
                'units' => $n,
                'monthly' => $list->quote($n)->monthly,
                'per_unit' => $list->quote($n)->perUnit,
            ]),
        ]);
    }
}
