<?php

namespace App\Modules\Rates;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\RatePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Comparador interno de precios: la misma estancia en cada tipología, plan de
 * tarifa y canal, con lo que queda después de la comisión del canal. Usa el
 * mismo cálculo que el motor de reservas y Channex (RateEngine::quote), así
 * que es lo que verá el cliente en cada sitio.
 *
 * Avisa de la paridad: un canal con comisión que sale más barato que el motor
 * de reservas propio hace que el cliente reserve fuera (y se pague comisión).
 */
class PriceComparison
{
    public const DIRECT = 'direct';

    public function __construct(private RateEngine $rates) {}

    /**
     * Canales que se comparan: la base (recepción y directas), el motor de
     * reservas y los canales con tarifa configurada.
     *
     * @return Collection<int, array{code: string, label: string, percent: string, own_prices: bool, commission: string}>
     */
    public function channels(Property $p): Collection
    {
        $configured = ChannelTariff::where('property_id', $p->id)->get()->keyBy('channel');

        return collect([self::DIRECT => 'Recepción y directas', ...Tariffs::CHANNELS])
            ->filter(fn ($label, $code) => in_array($code, [self::DIRECT, 'web'], true) || $configured->has($code))
            ->map(fn ($label, $code) => [
                'code' => $code,
                'label' => $code === self::DIRECT ? __('Recepción y directas') : __($label),
                'percent' => (string) ($configured[$code]->percent ?? '0.00'),
                'own_prices' => (bool) ($configured[$code]->own_prices ?? false),
                'commission' => (string) ($configured[$code]->commission_percent ?? '0.00'),
            ])->values();
    }

    /**
     * Precio de la estancia en cada tipología × plan × canal.
     *
     * @return array<int, array{unit_type_id: string, plan_id: string|null, cells: array<string, array{total: string, net: string, per_night: string, violations: array<int, string>}>, parity: array<int, string>}>
     */
    public function stay(Property $p, string $arrival, string $departure, int $adults, int $children = 0): array
    {
        $channels = $this->channels($p);
        $plans = $this->plans($p);
        $nights = max(1, CarbonImmutable::parse($arrival)->diffInDays(CarbonImmutable::parse($departure)));
        $rows = [];
        foreach ($this->sampleUnits($p) as $unit) {
            if ($adults + $children > max(1, (int) $unit->unitType->capacity)) {
                continue;
            }
            foreach ($plans as $plan) {
                $cells = [];
                foreach ($channels as $c) {
                    $q = $this->rates->quote($unit, $arrival, $departure, $adults, $children, $plan, $c['code'] === self::DIRECT ? null : $c['code']);
                    $total = (float) $q['total'];
                    $cells[$c['code']] = [
                        'total' => $this->money($total),
                        'net' => $this->money($total * (1 - (float) $c['commission'] / 100)),
                        'per_night' => $this->money($total / $nights),
                        'violations' => $q['violations'],
                    ];
                }
                $rows[] = [
                    'unit_type_id' => $unit->unit_type_id,
                    'plan_id' => $plan?->id,
                    'cells' => $cells,
                    'parity' => $this->parity($cells, $channels),
                ];
            }
        }

        return $rows;
    }

    /**
     * Precio de una noche (con la ocupación de la tipología) día a día para
     * una tipología y un plan, en cada canal.
     *
     * @return array<string, array<string, string>>  canal => fecha => precio
     */
    public function days(Property $p, string $unitTypeId, ?RatePlan $plan, string $from, int $days, int $adults): array
    {
        $unit = $this->sampleUnits($p)->firstWhere('unit_type_id', $unitTypeId);
        if (! $unit) {
            return [];
        }
        $to = CarbonImmutable::parse($from)->addDays($days)->toDateString();
        $out = [];
        foreach ($this->channels($p) as $c) {
            // Una «estancia» del primer al último día da el precio de cada noche.
            $q = $this->rates->quote($unit, $from, $to, $adults, 0, $plan, $c['code'] === self::DIRECT ? null : $c['code']);
            $out[$c['code']] = collect($q['nights'])->mapWithKeys(fn ($n) => [$n['date'] => $n['price']])->all();
        }

        return $out;
    }

    /** Planes activos (el de por defecto primero); sin planes, el precio sin plan. */
    public function plans(Property $p): Collection
    {
        $plans = RatePlan::where('property_id', $p->id)->where('active', true)->orderByDesc('is_default')->orderBy('sort')->orderBy('name')->get();

        return $plans->isEmpty() ? collect([null]) : $plans;
    }

    /**
     * Una unidad por tipología para calcular (las que no tienen precio propio
     * primero, que son las que siguen el precio de la tipología).
     *
     * @return Collection<int, Unit>
     */
    private function sampleUnits(Property $p): Collection
    {
        return $p->units()->with('unitType', 'property')->get()
            ->sortBy(fn (Unit $u) => [$u->base_rate === null ? 0 : 1, $u->name])
            ->unique('unit_type_id')
            ->sortBy(fn (Unit $u) => $u->unitType->name)
            ->values();
    }

    /**
     * Avisos de paridad: canales de pago más baratos que el motor propio.
     *
     * @return array<int, string>  códigos de canal más baratos que la web
     */
    private function parity(array $cells, Collection $channels): array
    {
        $web = isset($cells['web']) ? (float) $cells['web']['total'] : null;
        if ($web === null) {
            return [];
        }

        return $channels->filter(fn ($c) => ! in_array($c['code'], [self::DIRECT, 'web'], true) && (float) $cells[$c['code']]['total'] < $web - 0.004)
            ->pluck('code')->values()->all();
    }

    private function money(float $v): string
    {
        return number_format(round($v, 2), 2, '.', '');
    }
}
