<?php

namespace App\Modules\Demo;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\PriceSeason;
use App\Modules\Rates\Models\PriceSeasonDay;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Rates\Models\TariffPrice;
use App\Modules\Rates\Models\UnitCost;
use App\Modules\Rates\Tariffs;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Temporadas y tarifas de ejemplo para los alojamientos de la demo que no
 * tienen: las mismas que se configuraron a mano en «Apartamentos El Pajar».
 * Alta (Navidad, Semana Santa, verano), media y baja (otoño), precio por
 * tipología y temporada, recargos por canal, coste de limpieza y una estancia
 * mínima en agosto. Lo que ya está configurado no se toca.
 */
class DemoPricing
{
    /** Temporada => [color, factor sobre la tarifa base de la tipología]. */
    private const SEASONS = ['Alta' => ['#3b82f6', 1.35], 'Media' => ['#22a06b', 1.1], 'Baja' => ['#e5603b', 0.95]];

    /** Canal => [% sobre el precio, % de comisión]. */
    private const CHANNELS = ['booking' => [15, 18], 'airbnb' => [12, 3], 'expedia' => [8, 0], 'web' => [5, 0]];

    public function run(): void
    {
        foreach (Property::orderBy('name')->get() as $p) {
            if (PriceSeason::where('property_id', $p->id)->exists()) {
                continue;
            }
            $this->seasons($p);
            foreach (self::CHANNELS as $channel => [$percent, $commission]) {
                ChannelTariff::firstOrCreate(['property_id' => $p->id, 'channel' => $channel], ['percent' => $percent, 'own_prices' => false, 'commission_percent' => $commission]);
            }
            if (! UnitCost::where('property_id', $p->id)->exists()) {
                UnitCost::create(['property_id' => $p->id, 'unit_type_id' => null, 'name' => 'Limpieza', 'amount' => 10, 'vat_percent' => 10, 'per' => 'stay', 'sort' => 0]);
            }
            $august = Carbon::create(today()->month > 8 ? today()->year + 1 : today()->year, 8, 10);
            RateSeason::firstOrCreate(
                ['property_id' => $p->id, 'name' => 'Mínimo 4 noches', 'starts_on' => $august->toDateString()],
                ['unit_type_id' => null, 'ends_on' => $august->copy()->addDays(13)->toDateString(), 'min_stay' => 4, 'closed_to_arrival' => false, 'closed_to_departure' => false],
            );
        }
    }

    /** Las tres temporadas, el calendario de los próximos 13 meses y el precio de cada tipología. */
    private function seasons(Property $p): void
    {
        $ids = [];
        foreach (array_keys(self::SEASONS) as $sort => $name) {
            $ids[$name] = PriceSeason::create(['property_id' => $p->id, 'name' => $name, 'color' => self::SEASONS[$name][0], 'sort' => $sort + 1])->id;
        }

        $tenant = $p->tenant_id;
        $rows = [];
        for ($d = today()->startOfMonth(), $end = today()->addMonths(13)->endOfMonth(); $d->lte($end); $d->addDay()) {
            $rows[] = ['id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'property_id' => $p->id, 'date' => $d->toDateString(), 'price_season_id' => $ids[$this->seasonFor($d)]];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            PriceSeasonDay::insert($chunk);
        }

        $types = UnitType::whereIn('id', Unit::where('property_id', $p->id)->select('unit_type_id'))->get();
        foreach ($types as $type) {
            foreach (self::SEASONS as $name => [, $factor]) {
                TariffPrice::create([
                    'property_id' => $p->id, 'tariff' => Tariffs::BASE, 'price_season_id' => $ids[$name], 'unit_type_id' => $type->id,
                    'price' => max(5, round((float) $type->base_rate * $factor / 5) * 5),
                ]);
            }
        }
    }

    /** El mismo reparto que el ejemplo: Navidad, Semana Santa y verano en alta; otoño en baja. */
    private function seasonFor(Carbon $d): string
    {
        return match (true) {
            $d->month === 12, $d->month === 1 && $d->day <= 10 => 'Alta',
            $d->month === 4 && $d->day <= 17, in_array($d->month, [7, 8], true), $d->month === 9 && $d->day <= 13 => 'Alta',
            $d->month >= 9 && $d->month <= 11, $d->month === 3 && $d->day > 24 => 'Baja',
            default => 'Media',
        };
    }
}
