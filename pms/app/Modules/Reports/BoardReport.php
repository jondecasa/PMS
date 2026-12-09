<?php

namespace App\Modules\Reports;

use App\Modules\Products\Models\Product;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * Informe de régimen: cuántos desayunos, comidas y cenas hay que servir cada
 * día, separando adultos y niños, para la cocina y las compras.
 *
 * Salen de dos sitios:
 * - El régimen del plan de tarifa de la reserva (con desayuno, media pensión,
 *   pensión completa), para todos sus huéspedes.
 * - Los extras del catálogo marcados como comida (p. ej. «Desayuno» por persona
 *   y noche comprado en la web), si el plan no la incluía ya.
 *
 * Qué día cuenta cada comida (lo normal en hostelería):
 * - Desayuno y comida: la mañana y el mediodía siguientes a cada noche (de la llegada +1 a la salida).
 * - Cena: la noche de cada noche de estancia (de la llegada a la víspera de la salida).
 */
class BoardReport
{
    public const MEALS = ['breakfast', 'lunch', 'dinner'];

    private const BOARD_MEALS = [
        'none' => [],
        'breakfast' => ['breakfast'],
        'half' => ['breakfast', 'dinner'],
        'full' => ['breakfast', 'lunch', 'dinner'],
    ];

    /** Reservas con huéspedes esperados o en casa (las pendientes de pago también: la cocina las tiene que prever). */
    private const ACTIVE = [Reservation::PENDING, Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT];

    /** Hasta cuántos días se da el detalle por reserva. */
    public const DETAIL_DAYS = 62;

    /**
     * @param  array<int, string>  $propertyIds
     * @return array{rows: array<int, array<string, mixed>>, totals: array<string, mixed>, detail: array<string, array<int, array<string, mixed>>>|null}
     */
    public function run(array $propertyIds, string $from, string $to): array
    {
        $days = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'guests' => [0, 0], 'breakfast' => [0, 0], 'lunch' => [0, 0], 'dinner' => [0, 0]];
        }
        $withDetail = count($days) <= self::DETAIL_DAYS;
        $detail = [];

        $reservations = Reservation::with(['unit:id,name', 'property:id,name', 'ratePlan:id,name,board'])
            ->whereIn('property_id', $propertyIds)->whereIn('status', self::ACTIVE)
            ->where('arrival', '<=', $to)->where('departure', '>=', $from)
            ->orderBy('arrival')->get();
        $meals = Product::whereIn('property_id', $propertyIds)->whereNotNull('meal')->get(['id', 'meal', 'pricing'])->keyBy('id');
        $charges = $meals->isEmpty() ? collect() : Charge::whereIn('reservation_id', $reservations->pluck('id'))->whereIn('product_id', $meals->keys())
            ->whereNull('voided_at')->get(['reservation_id', 'product_id', 'quantity', 'service_date'])->groupBy('reservation_id');

        foreach ($reservations as $r) {
            $a = (int) $r->adults;
            $c = (int) $r->children;
            $plan = self::BOARD_MEALS[$r->ratePlan?->board ?? 'none'] ?? [];
            /** @var array<string, array<string, array{0: int, 1: int}>> $served  fecha → comida → [adultos, niños] */
            $served = [];
            $add = function (string $date, string $meal, int $adults, int $children) use (&$served) {
                $served[$date][$meal][0] = ($served[$date][$meal][0] ?? 0) + $adults;
                $served[$date][$meal][1] = ($served[$date][$meal][1] ?? 0) + $children;
            };

            foreach ($plan as $meal) {
                foreach ($this->mealDays($r, $meal) as $date) {
                    $add($date, $meal, $a, $c);
                }
            }
            foreach ($charges[$r->id] ?? [] as $charge) {
                $product = $meals[$charge->product_id];
                if (in_array($product->meal, $plan, true)) {
                    continue; // ya va en el régimen
                }
                $q = (int) round((float) $charge->quantity);
                $mealDays = $this->mealDays($r, $product->meal);
                match ($product->pricing) {
                    // Por persona y noche: tantas personas cada día como cubre la cantidad.
                    'person_night' => (function () use ($q, $a, $c, $mealDays, $product, $add, $r) {
                        $persons = min($a + $c, (int) round($q / max(1, $r->nights())));
                        foreach ($mealDays as $date) {
                            $add($date, $product->meal, min($a, $persons), $persons - min($a, $persons));
                        }
                    })(),
                    // Por noche: todos los huéspedes, tantos días como noches pagadas.
                    'night' => array_map(fn ($date) => $add($date, $product->meal, $a, $c), array_slice($mealDays, 0, max(1, $q))),
                    // Por unidad: esas raciones el día del cargo; primero los adultos, luego los niños y lo que sobre (invitados), como adultos.
                    default => $add($charge->service_date->toDateString(), $product->meal, min($a, $q) + max(0, $q - $a - $c), min($c, max(0, $q - $a))),
                };
            }

            // Huéspedes que duermen cada noche.
            for ($d = CarbonImmutable::parse($r->arrival); $d->lt($r->departure); $d = $d->addDay()) {
                $key = $d->toDateString();
                if (isset($days[$key])) {
                    $days[$key]['guests'][0] += $a;
                    $days[$key]['guests'][1] += $c;
                }
            }
            foreach ($served as $date => $byMeal) {
                if (! isset($days[$date])) {
                    continue;
                }
                foreach ($byMeal as $meal => [$ma, $mc]) {
                    $days[$date][$meal][0] += $ma;
                    $days[$date][$meal][1] += $mc;
                }
                if ($withDetail) {
                    $detail[$date][] = [
                        'reservation_id' => $r->id, 'code' => $r->code, 'holder' => $r->holder_name, 'property' => $r->property->name,
                        'unit' => $r->unit?->name, 'board' => $r->ratePlan?->board ?? 'none', 'plan' => $r->ratePlan?->name,
                        'adults' => $a, 'children' => $c,
                        'meals' => collect(self::MEALS)->mapWithKeys(fn ($m) => [$m => $byMeal[$m] ?? null])->filter()->all(),
                    ];
                }
            }
        }

        $rows = array_values($days);
        $totals = ['guests' => [0, 0], 'breakfast' => [0, 0], 'lunch' => [0, 0], 'dinner' => [0, 0]];
        foreach ($rows as $row) {
            foreach ($totals as $k => $_) {
                $totals[$k][0] += $row[$k][0];
                $totals[$k][1] += $row[$k][1];
            }
        }

        return ['rows' => $rows, 'totals' => $totals, 'detail' => $withDetail ? $detail : null, 'boards' => array_map(fn ($l) => __($l), RatePlan::BOARDS)];
    }

    /** Días en que se sirve una comida a una reserva. @return array<int, string> */
    private function mealDays(Reservation $r, string $meal): array
    {
        $arrival = CarbonImmutable::parse($r->arrival);
        $departure = CarbonImmutable::parse($r->departure);
        [$start, $end] = $meal === 'dinner' ? [$arrival, $departure->subDay()] : [$arrival->addDay(), $departure];
        $out = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }
}
