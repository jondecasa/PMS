<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Channels\ChannelManager;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\DailyRate;
use App\Modules\Rates\Models\PriceSeason;
use App\Modules\Rates\Models\PriceSeasonDay;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Rates\Models\TariffPrice;
use App\Modules\Rates\Models\UnitCost;
use App\Modules\Rates\PriceComparison;
use App\Modules\Rates\Tariffs;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Precios en el modelo ARI (Availability, Rates, Inventory): el precio de cada
 * noche sale de la tipología, la tarifa (la base o la de un canal) y la fecha.
 *
 * - Temporadas: se crean con un color y se pintan en el calendario, una por día.
 *   Encima se puede fijar un precio manual a días sueltos (DailyRate).
 * - Tarifas: precio por tipología y temporada en la base y, en cada canal, la
 *   base más un % o precios propios; suplementos por adulto y niño extra.
 * - Costes: lo que cuesta cada estancia al alojamiento (limpieza…), con IVA,
 *   y la comisión de cada canal: con ellos, el margen de cada tarifa.
 */
class PricesController extends Controller
{
    public const COLORS = ['#3b82f6', '#22a06b', '#e0a400', '#e5603b', '#9b59b6', '#14a3a3', '#d6457f', '#6b7280'];

    public function __construct(private PropertyAccess $access) {}

    // ---------- Temporadas ----------

    public function seasons(Request $request): Response
    {
        $p = $this->property($request);
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? now()->year);
        $from = "{$year}-01-01";
        $to = ($year + 1).'-01-01';

        $days = PriceSeasonDay::where('property_id', $p->id)->where('date', '>=', $from)->where('date', '<', $to)->get(['date', 'price_season_id'])
            ->mapWithKeys(fn ($d) => [substr((string) $d->date, 0, 10) => $d->price_season_id]);
        // Días con precio manual: cuántas tipologías lo tienen.
        $manual = DailyRate::where('property_id', $p->id)->where('date', '>=', $from)->where('date', '<', $to)->get(['date'])
            ->countBy(fn ($d) => substr((string) $d->getRawOriginal('date'), 0, 10));

        return Inertia::render('Prices/Seasons', [
            ...$this->common($request, $p),
            'year' => $year,
            'today' => now()->toDateString(),
            'days' => (object) $days->all(),
            'manual' => (object) $manual->all(),
            'colors' => self::COLORS,
        ]);
    }

    public function storeSeason(Request $request): RedirectResponse
    {
        $data = $this->seasonData($request, null);
        $p = $this->assertProperty($request, $data['property_id']);
        PriceSeason::create([...$data, 'sort' => (int) PriceSeason::where('property_id', $p->id)->max('sort') + 1]);

        return back()->with('success', __('Temporada creada. Píntala en el calendario.'));
    }

    public function updateSeason(Request $request, PriceSeason $season): RedirectResponse
    {
        $this->assertProperty($request, $season->property_id);
        $season->update($this->seasonData($request, $season));

        return back()->with('success', __('Temporada guardada.'));
    }

    public function destroySeason(Request $request, PriceSeason $season): RedirectResponse
    {
        $this->assertProperty($request, $season->property_id);
        $season->delete(); // sus días y precios se van con ella

        return back()->with('success', __('Temporada borrada: sus días vuelven al precio base.'));
    }

    /** Pinta una temporada en un rango de días (o lo borra, sin temporada). */
    public function paint(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'price_season_id' => ['nullable', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $p = $this->assertProperty($request, $data['property_id']);
        $season = $data['price_season_id'] ?? null;
        if ($season && ! PriceSeason::where('property_id', $p->id)->whereKey($season)->exists()) {
            abort(404);
        }
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        if ($from->diffInDays($to) >= RatesCalendarController::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => __('El rango no puede pasar de :n días.', ['n' => RatesCalendarController::MAX_RANGE_DAYS])]);
        }

        $tenantId = app(TenantContext::class)->require(PriceSeasonDay::class)->id;
        DB::transaction(function () use ($p, $season, $from, $to, $tenantId) {
            PriceSeasonDay::where('property_id', $p->id)->where('date', '>=', $from->toDateString())->where('date', '<=', $to->toDateString())->delete();
            if (! $season) {
                return;
            }
            $rows = [];
            for ($d = $from; $d->lte($to); $d = $d->addDay()) {
                $rows[] = ['id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'property_id' => $p->id, 'date' => $d->toDateString(), 'price_season_id' => $season];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                PriceSeasonDay::insert($chunk);
            }
        });
        // Altas y bajas masivas (sin eventos de modelo): se apuntan a mano para Channex.
        app(ChannelManager::class)->touch($p->id, 'rates', $from->toDateString(), $to->toDateString());

        $n = (int) $from->diffInDays($to) + 1;

        return back()->with('success', $season
            ? trans_choice('{1} :n día pintado.|[2,*] :n días pintados.', $n, ['n' => $n])
            : trans_choice('{1} :n día sin temporada.|[2,*] :n días sin temporada.', $n, ['n' => $n]));
    }

    // ---------- Tarifas ----------

    public function tariffs(Request $request): Response
    {
        $p = $this->property($request);
        $tariff = $request->validate(['tariff' => ['nullable', Rule::in(Tariffs::all())]])['tariff'] ?? Tariffs::BASE;
        $configured = ChannelTariff::where('property_id', $p->id)->get()->keyBy('channel');

        $prices = [];
        foreach (TariffPrice::where('property_id', $p->id)->get() as $tp) {
            $prices[$tp->tariff][$tp->price_season_id][$tp->unit_type_id] = [
                'price' => $tp->price, 'extra_adult' => $tp->extra_adult, 'extra_child' => $tp->extra_child,
            ];
        }

        return Inertia::render('Prices/Tariffs', [
            ...$this->common($request, $p),
            'tariff' => $tariff,
            'channels' => collect(Tariffs::CHANNELS)->map(fn ($label, $code) => [
                'code' => $code, 'label' => __($label), 'configured' => $configured->has($code),
                'percent' => $configured[$code]->percent ?? '0.00',
                'own_prices' => (bool) ($configured[$code]->own_prices ?? false),
                'commission_percent' => $configured[$code]->commission_percent ?? '0.00',
            ])->values(),
            'prices' => (object) $prices,
        ]);
    }

    /** Guarda una tarifa: el enlace con la base (si es de un canal) y su tabla de precios. */
    public function saveTariff(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'tariff' => ['required', Rule::in(Tariffs::all())],
            'percent' => ['nullable', 'numeric', 'min:-50', 'max:200'],
            'own_prices' => ['boolean'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:60'],
            'prices' => ['array'],
            'prices.*.price_season_id' => ['required', 'uuid'],
            'prices.*.unit_type_id' => ['required', 'uuid'],
            'prices.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'prices.*.extra_adult' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'prices.*.extra_child' => ['nullable', 'numeric', 'min:0', 'max:9999'],
        ], [], ['prices.*.price' => __('precio'), 'prices.*.extra_adult' => __('adulto extra'), 'prices.*.extra_child' => __('niño extra')]);
        $p = $this->assertProperty($request, $data['property_id']);
        $seasons = PriceSeason::where('property_id', $p->id)->pluck('id')->all();
        $types = $this->types($p)->pluck('id')->all();

        DB::transaction(function () use ($p, $data, $seasons, $types) {
            if ($data['tariff'] !== Tariffs::BASE) {
                ChannelTariff::updateOrCreate(['property_id' => $p->id, 'channel' => $data['tariff']], [
                    'percent' => $data['percent'] ?? 0,
                    'own_prices' => (bool) ($data['own_prices'] ?? false),
                    'commission_percent' => $data['commission_percent'] ?? 0,
                ]);
            }
            foreach ($data['prices'] ?? [] as $row) {
                if (! in_array($row['price_season_id'], $seasons, true) || ! in_array($row['unit_type_id'], $types, true)) {
                    continue; // de otro alojamiento o ya borrada: se ignora
                }
                $key = ['property_id' => $p->id, 'tariff' => $data['tariff'], 'price_season_id' => $row['price_season_id'], 'unit_type_id' => $row['unit_type_id']];
                $values = collect($row)->only('price', 'extra_adult', 'extra_child')->map(fn ($v) => $v === '' ? null : $v);
                $existing = TariffPrice::where($key)->first();
                if ($values->filter(fn ($v) => $v !== null)->isEmpty()) {
                    $existing?->delete();
                } elseif ($existing) {
                    $existing->fill($values->all());
                    $existing->isDirty() && $existing->save();
                } else {
                    TariffPrice::create([...$key, ...$values->all()]);
                }
            }
        });

        return back()->with('success', __('Tarifa guardada.'));
    }

    // ---------- Comparador ----------

    /**
     * La misma estancia en cada tipología, plan y canal (lo que paga el cliente
     * y lo que queda tras la comisión), y una tipología día a día.
     */
    public function compare(Request $request, PriceComparison $compare): Response
    {
        $p = $this->property($request);
        $data = $request->validate([
            'arrival' => ['nullable', 'date_format:Y-m-d'],
            'nights' => ['nullable', 'integer', 'between:1,30'],
            'adults' => ['nullable', 'integer', 'between:1,20'],
            'children' => ['nullable', 'integer', 'between:0,10'],
            'type' => ['nullable', 'uuid'],
            'plan' => ['nullable', 'uuid'],
        ]);
        $arrival = $data['arrival'] ?? now()->toDateString();
        $nights = (int) ($data['nights'] ?? 2);
        $adults = (int) ($data['adults'] ?? 2);
        $children = (int) ($data['children'] ?? 0);
        $departure = CarbonImmutable::parse($arrival)->addDays($nights)->toDateString();
        $common = $this->common($request, $p);
        $types = collect($common['unit_types'])->where('units', '>', 0);
        $type = $types->firstWhere('id', $data['type'] ?? null)['id'] ?? $types->first()['id'] ?? null;
        $plans = $compare->plans($p);
        $plan = $plans->filter()->firstWhere('id', $data['plan'] ?? null) ?? $plans->first();
        $typeCapacity = (int) ($types->firstWhere('id', $type)['capacity'] ?? 2);

        return Inertia::render('Prices/Compare', [
            ...$common,
            'search' => ['arrival' => $arrival, 'nights' => $nights, 'adults' => $adults, 'children' => $children, 'type' => $type, 'plan' => $plan?->id],
            'channels' => $compare->channels($p),
            'plans' => $plans->filter()->map(fn ($pl) => $pl->only('id', 'name', 'percent', 'per_guest', 'refundable', 'board'))->values(),
            'rows' => $compare->stay($p, $arrival, $departure, $adults, $children),
            'days' => $type ? (object) $compare->days($p, $type, $plan, $arrival, 14, min($adults, $typeCapacity)) : (object) [],
            'today' => now()->toDateString(),
        ]);
    }

    // ---------- Costes ----------

    public function costs(Request $request): Response
    {
        $p = $this->property($request);
        $prices = [];
        foreach (TariffPrice::where('property_id', $p->id)->whereNotNull('price')->get() as $tp) {
            $prices[$tp->tariff][$tp->price_season_id][$tp->unit_type_id] = $tp->price;
        }

        return Inertia::render('Prices/Costs', [
            ...$this->common($request, $p),
            'costs' => UnitCost::where('property_id', $p->id)->orderBy('sort')->orderBy('name')->get()
                ->map(fn (UnitCost $c) => [...$c->only('id', 'unit_type_id', 'name', 'amount', 'vat_percent', 'per'), 'gross' => number_format($c->gross(), 2, '.', '')]),
            'per' => collect(UnitCost::PER)->map(fn ($l) => __($l)),
            'channels' => collect(Tariffs::CHANNELS)->map(function ($label, $code) use ($p) {
                $c = ChannelTariff::where('property_id', $p->id)->where('channel', $code)->first();

                return ['code' => $code, 'label' => __($label), 'percent' => $c->percent ?? '0.00', 'own_prices' => (bool) ($c->own_prices ?? false), 'commission_percent' => $c->commission_percent ?? '0.00'];
            })->values(),
            'prices' => (object) $prices,
        ]);
    }

    public function storeCost(Request $request): RedirectResponse
    {
        $data = $this->costData($request);
        $this->assertProperty($request, $data['property_id']);
        UnitCost::create($data);

        return back()->with('success', __('Coste añadido.'));
    }

    public function updateCost(Request $request, UnitCost $cost): RedirectResponse
    {
        $this->assertProperty($request, $cost->property_id);
        $cost->update(collect($this->costData($request, $cost))->except('property_id')->all());

        return back()->with('success', __('Coste guardado.'));
    }

    public function destroyCost(Request $request, UnitCost $cost): RedirectResponse
    {
        $this->assertProperty($request, $cost->property_id);
        $cost->delete();

        return back()->with('success', __('Coste borrado.'));
    }

    // ---------- Restricciones ----------

    /**
     * Calendario de restricciones: estancia mínima y cierres a llegadas o
     * salidas por periodos (rate_seasons). Si se solapan, cada día manda la
     * estancia mínima más alta y basta un cierre.
     */
    public function restrictions(Request $request): Response
    {
        $p = $this->property($request);
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100'], 'type' => ['nullable', 'uuid']]);
        $year = (int) ($data['year'] ?? now()->year);
        $type = $data['type'] ?? null;
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        $periods = RateSeason::where('property_id', $p->id)->orderBy('starts_on')->orderBy('ends_on')->get();
        $days = [];
        foreach ($periods as $r) {
            // Con una tipología elegida, las suyas y las de todas; sin elegir, solo las de todas.
            if ($r->unit_type_id !== null && $r->unit_type_id !== $type) {
                continue;
            }
            $start = max($r->starts_on->toDateString(), $from);
            $end = min($r->ends_on->toDateString(), $to);
            for ($d = CarbonImmutable::parse($start); $d->toDateString() <= $end; $d = $d->addDay()) {
                $k = $d->toDateString();
                $cur = $days[$k] ?? ['min' => 1, 'cta' => false, 'ctd' => false];
                $days[$k] = [
                    'min' => max($cur['min'], (int) ($r->min_stay ?? 1)),
                    'cta' => $cur['cta'] || $r->closed_to_arrival,
                    'ctd' => $cur['ctd'] || $r->closed_to_departure,
                ];
            }
        }

        return Inertia::render('Prices/Restrictions', [
            ...$this->common($request, $p),
            'year' => $year,
            'today' => now()->toDateString(),
            'type' => $type,
            'days' => (object) $days,
            'periods' => $periods->map(fn (RateSeason $r) => [
                ...$r->only('id', 'name', 'unit_type_id', 'min_stay', 'closed_to_arrival', 'closed_to_departure'),
                'starts_on' => $r->starts_on->toDateString(), 'ends_on' => $r->ends_on->toDateString(),
            ])->values(),
        ]);
    }

    public function storeRestriction(Request $request): RedirectResponse
    {
        $data = $this->restrictionData($request);
        $this->assertProperty($request, $data['property_id']);
        RateSeason::create($data);

        return back()->with('success', __('Restricción guardada.'));
    }

    public function updateRestriction(Request $request, RateSeason $restriction): RedirectResponse
    {
        $this->assertProperty($request, $restriction->property_id);
        $restriction->update(collect($this->restrictionData($request, $restriction))->except('property_id')->all());

        return back()->with('success', __('Restricción guardada.'));
    }

    public function destroyRestriction(Request $request, RateSeason $restriction): RedirectResponse
    {
        $this->assertProperty($request, $restriction->property_id);
        $restriction->delete();

        return back()->with('success', __('Restricción borrada.'));
    }

    /**
     * Quita las restricciones de unos días: los periodos que caen dentro se
     * borran y los que los pisan se recortan (o se parten en dos).
     */
    public function clearRestrictions(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'unit_type_id' => ['nullable', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $p = $this->assertProperty($request, $data['property_id']);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        $type = $data['unit_type_id'] ?? null;

        $n = 0;
        DB::transaction(function () use ($p, $from, $to, $type, &$n) {
            $hit = RateSeason::where('property_id', $p->id)
                ->where(fn ($q) => $type ? $q->where('unit_type_id', $type) : $q->whereNull('unit_type_id'))
                ->whereDate('starts_on', '<=', $to->toDateString())->whereDate('ends_on', '>=', $from->toDateString())->get();
            foreach ($hit as $r) {
                $n++;
                $left = $r->starts_on->lt($from);
                $right = $r->ends_on->gt($to);
                if ($left && $right) {
                    $r->replicate()->fill(['starts_on' => $to->addDay()->toDateString()])->save();
                }
                if ($left) {
                    $r->update(['ends_on' => $from->subDay()->toDateString()]);
                } elseif ($right) {
                    $r->update(['starts_on' => $to->addDay()->toDateString()]);
                } else {
                    $r->delete();
                }
            }
        });

        return back()->with('success', $n ? __('Restricciones quitadas de esos días.') : __('Esos días no tenían restricciones.'));
    }

    private function restrictionData(Request $request, ?RateSeason $restriction = null): array
    {
        $data = $request->validate([
            'property_id' => [$restriction ? 'prohibited' : 'required', 'uuid'],
            'unit_type_id' => ['nullable', 'uuid', fn ($a, $v, $fail) => UnitType::whereKey($v)->exists() || $fail(__('No existe.'))],
            'name' => ['nullable', 'string', 'max:80'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'min_stay' => ['nullable', 'integer', 'min:1', 'max:60'],
            'closed_to_arrival' => ['boolean'],
            'closed_to_departure' => ['boolean'],
        ], [], ['min_stay' => __('noches mínimas'), 'ends_on' => __('hasta')]);
        $min = ($data['min_stay'] ?? 1) > 1 ? (int) $data['min_stay'] : null;
        $cta = (bool) ($data['closed_to_arrival'] ?? false);
        $ctd = (bool) ($data['closed_to_departure'] ?? false);
        if (! $min && ! $cta && ! $ctd) {
            throw ValidationException::withMessages(['min_stay' => __('Pon una estancia mínima de 2 noches o más, o cierra a llegadas o salidas.')]);
        }

        return [
            ...collect($data)->only('property_id', 'starts_on', 'ends_on')->all(),
            'unit_type_id' => $data['unit_type_id'] ?? null,
            'name' => trim((string) ($data['name'] ?? '')) ?: ($min ? __('Mínimo :n noches', ['n' => $min]) : __('Cierre')),
            'min_stay' => $min, 'closed_to_arrival' => $cta, 'closed_to_departure' => $ctd,
        ];
    }

    // ---------- comunes ----------

    /** Alojamiento elegido (?property=) entre los que la persona puede ver. */
    private function property(Request $request): Property
    {
        $ids = $this->access->scopeIds($request);
        $id = $request->query('property');

        return Property::whereIn('id', $ids)->when($id, fn ($q) => $q->whereKey($id))->orderBy('name')->first()
            ?? Property::whereIn('id', $ids)->orderBy('name')->firstOrFail();
    }

    private function assertProperty(Request $request, string $id): Property
    {
        $this->access->assert($request->user(), $id);

        return Property::findOrFail($id);
    }

    /** Tipologías con unidades en el alojamiento. */
    private function types(Property $p): Collection
    {
        return UnitType::whereIn('id', $p->units()->select('unit_type_id'))->orderBy('base_rate')->orderBy('name')->get();
    }

    /** Lo que comparten las tres pestañas. */
    private function common(Request $request, Property $p): array
    {
        $units = $p->units()->get()->countBy('unit_type_id');

        return [
            'properties' => Property::whereIn('id', $this->access->scopeIds($request))->orderBy('name')->get()->map(fn ($x) => $x->only('id', 'name', 'type')),
            'property' => $p->only('id', 'name', 'weekend_percent'),
            'seasons' => PriceSeason::where('property_id', $p->id)->withCount('days')->orderBy('sort')->orderBy('name')->get()
                ->map(fn (PriceSeason $s) => [...$s->only('id', 'name', 'color'), 'days' => $s->days_count]),
            'unit_types' => $this->types($p)->map(fn (UnitType $t) => [
                ...$t->only('id', 'name', 'capacity', 'base_rate', 'extra_adult', 'extra_child'),
                'included_guests' => $t->included_guests ?? $t->capacity,
                'units' => $units[$t->id] ?? 0,
            ]),
        ];
    }

    private function seasonData(Request $request, ?PriceSeason $season): array
    {
        $data = $request->validate([
            'property_id' => [$season ? 'prohibited' : 'required', 'uuid'],
            'name' => ['required', 'string', 'max:60', Rule::unique('price_seasons')->where('property_id', $season?->property_id ?? $request->input('property_id'))
                ->where('tenant_id', app(TenantContext::class)->require(PriceSeason::class)->id)->ignore($season?->id)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], [], ['name' => __('nombre')]);

        return $data;
    }

    private function costData(Request $request, ?UnitCost $cost = null): array
    {
        $data = $request->validate([
            'property_id' => [$cost ? 'prohibited' : 'required', 'uuid'],
            'unit_type_id' => ['nullable', 'uuid', fn ($a, $v, $fail) => UnitType::whereKey($v)->exists() || $fail(__('No existe.'))],
            'name' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:0', 'max:99999'],
            'vat_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'per' => ['required', Rule::in(array_keys(UnitCost::PER))],
        ], [], ['amount' => __('importe'), 'vat_percent' => __('IVA')]);

        return [...$data, 'unit_type_id' => $data['unit_type_id'] ?? null];
    }
}
