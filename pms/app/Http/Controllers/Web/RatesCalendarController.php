<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Channels\ChannelManager;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Rates\Models\DailyRate;
use App\Modules\Rates\RateEngine;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Calendario de precios: vista día a día de las tarifas de cada tipología y
 * precio fijado para fechas concretas (DailyRate), que en RateEngine manda
 * sobre la base, la temporada y el fin de semana.
 */
class RatesCalendarController extends Controller
{
    /** Rango máximo que se puede cambiar de una vez (dos años). */
    public const MAX_RANGE_DAYS = 731;

    public function __construct(private PropertyAccess $access, private RateEngine $rates) {}

    public function index(Request $request): Response
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'in:14,28,42'],
        ]);
        $days = (int) ($data['days'] ?? 28);
        $from = CarbonImmutable::parse($data['from'] ?? now()->toDateString());
        $to = $from->addDays($days);

        $properties = Property::whereIn('id', $this->access->scopeIds($request))
            ->with('units.unitType')->orderBy('name')->get();

        $types = [];
        $cells = [];
        foreach ($properties as $p) {
            $used = $p->units->pluck('unitType')->unique('id')->sortBy(fn ($t) => [(float) $t->base_rate, $t->name]);
            foreach ($used as $t) {
                $guests = $t->included_guests ?? $t->capacity;
                $types[] = [
                    ...$t->only('id', 'name', 'capacity', 'base_rate'),
                    'property_id' => $p->id,
                    'guests' => $guests,
                    'units' => $p->units->where('unit_type_id', $t->id)->count(),
                    // Unidades con precio propio: el calendario también manda sobre él.
                    'own_price_units' => $p->units->where('unit_type_id', $t->id)->whereNotNull('base_rate')->count(),
                ];

                // Precio de la tipología (no el propio de cada unidad), como el que va a los canales.
                $unit = (new Unit(['property_id' => $p->id, 'unit_type_id' => $t->id]))
                    ->setRelation('unitType', $t)->setRelation('property', $p);
                $quote = $this->rates->quote($unit, $from->toDateString(), $to->toDateString(), $guests, 0);
                $restrictions = $this->rates->dailyRestrictions($p, $t->id, $from->toDateString(), $to->subDay()->toDateString());
                foreach ($quote['nights'] as $n) {
                    $r = $restrictions[$n['date']];
                    $cells["{$p->id}:{$t->id}"][$n['date']] = [
                        'price' => $n['price'], 'source' => $n['source'], 'season' => $n['season'],
                        'min_stay' => $r['min_stay'], 'cta' => $r['closed_to_arrival'], 'ctd' => $r['closed_to_departure'],
                    ];
                }
            }
        }

        return Inertia::render('Rates', [
            'today' => now()->toDateString(),
            'from' => $from->toDateString(),
            'days' => $days,
            'properties' => $properties->map(fn ($p) => $p->only('id', 'name', 'type'))->values(),
            'unit_types' => $types,
            'cells' => (object) $cells,
        ]);
    }

    /**
     * Fija (o quita, con precio vacío) el precio de las noches de un rango para
     * una o varias tipologías de un alojamiento. Los días de la semana son
     * ISO: 1 = lunes … 7 = domingo.
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'unit_type_ids' => ['required', 'array', 'min:1'],
            'unit_type_ids.*' => ['uuid', 'distinct'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'weekdays' => ['required', 'array', 'min:1'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ], [], [
            'unit_type_ids' => __('tipologías'),
            'weekdays' => __('días de la semana'),
            'price' => __('precio'),
        ]);

        $this->access->assert($request->user(), $data['property_id']);
        $typeIds = array_values(array_unique($data['unit_type_ids']));
        if (UnitType::whereIn('id', $typeIds)->count() !== count($typeIds)) {
            abort(404);
        }

        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        if ($from->diffInDays($to) >= self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => __('El rango no puede pasar de :n días.', ['n' => self::MAX_RANGE_DAYS])]);
        }

        $dates = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            if (in_array($d->dayOfWeekIso, $data['weekdays'], true)) {
                $dates[] = $d->toDateString();
            }
        }
        if (! $dates) {
            throw ValidationException::withMessages(['weekdays' => __('Ningún día del rango cae en los días de la semana elegidos.')]);
        }

        $price = $data['price'] ?? null;
        $tenantId = app(TenantContext::class)->require(DailyRate::class)->id;

        DB::transaction(function () use ($data, $typeIds, $dates, $price, $tenantId) {
            foreach (array_chunk($dates, 500) as $chunk) {
                DailyRate::where('property_id', $data['property_id'])->whereIn('unit_type_id', $typeIds)
                    ->whereIn('date', $chunk)->delete();
            }
            if ($price === null || $price === '') {
                return;
            }
            $now = now();
            $rows = [];
            foreach ($typeIds as $typeId) {
                foreach ($dates as $date) {
                    $rows[] = [
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'property_id' => $data['property_id'],
                        'unit_type_id' => $typeId, 'date' => $date, 'price' => number_format((float) $price, 2, '.', ''),
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DailyRate::insert($chunk);
            }
        });

        // Altas y bajas masivas (sin eventos de modelo): se apuntan a mano para Channex.
        app(ChannelManager::class)->touch($data['property_id'], 'rates', $dates[0], end($dates));

        $n = count($dates) * count($typeIds);

        return back()->with('success', $price === null || $price === ''
            ? trans_choice('{1} :n noche vuelve al precio calculado.|[2,*] :n noches vuelven al precio calculado.', $n, ['n' => $n])
            : trans_choice('{1} :n noche a :price.|[2,*] :n noches a :price.', $n, ['n' => $n, 'price' => \App\Support\Money::format($price)]));
    }
}
