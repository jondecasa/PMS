<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\DailyRate;
use App\Modules\Reservations\Pricing;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Calendario de tarifas: precio por noche de cada tipología en cada
 * alojamiento. Se edita por rangos de fechas y días de la semana.
 */
class RatesController extends Controller
{
    /** Rango máximo que se puede cambiar de una vez (dos años). */
    public const MAX_RANGE_DAYS = 731;

    public function __construct(private PropertyAccess $access, private Pricing $pricing) {}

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
        $rates = [];
        foreach ($properties as $p) {
            $used = $p->units->pluck('unitType')->unique('id')->sortBy(fn ($t) => [(float) $t->base_rate, $t->name]);
            foreach ($used as $t) {
                $types[] = [
                    ...$t->only('id', 'name', 'capacity', 'base_rate'),
                    'property_id' => $p->id,
                    'units' => $p->units->where('unit_type_id', $t->id)->count(),
                    // Unidades con precio propio: el calendario también manda sobre él.
                    'own_price_units' => $p->units->where('unit_type_id', $t->id)->whereNotNull('base_rate')->count(),
                ];
            }
            foreach ($this->pricing->calendar($p->id, $used->pluck('id')->all(), $from->toDateString(), $to->toDateString()) as $typeId => $byDate) {
                $rates["{$p->id}:{$typeId}"] = $byDate;
            }
        }

        return Inertia::render('Rates', [
            'today' => now()->toDateString(),
            'from' => $from->toDateString(),
            'days' => $days,
            'properties' => $properties->map(fn ($p) => $p->only('id', 'name', 'type'))->values(),
            'unit_types' => $types,
            'rates' => (object) $rates,
            'weekend_surcharge' => Pricing::WEEKEND_SURCHARGE,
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

        $n = count($dates) * count($typeIds);

        return back()->with('success', $price === null || $price === ''
            ? trans_choice('{1} :n noche vuelve al precio por defecto.|[2,*] :n noches vuelven al precio por defecto.', $n, ['n' => $n])
            : trans_choice('{1} :n noche a :price.|[2,*] :n noches a :price.', $n, ['n' => $n, 'price' => \App\Support\Money::format($price)]));
    }

    /** Presupuesto de una estancia para el formulario de nueva reserva. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
        ]);
        $unit = Unit::with('unitType')->findOrFail($data['unit_id']);
        $this->access->assert($request->user(), $unit->property_id);
        if (CarbonImmutable::parse($data['arrival'])->diffInDays($data['departure']) > 366) {
            abort(422);
        }

        $nights = $this->pricing->nightly($unit, $data['arrival'], $data['departure']);

        return response()->json([
            'total' => number_format(array_sum($nights), 2, '.', ''),
            'nights' => collect($nights)->map(fn ($p, $d) => ['date' => $d, 'price' => number_format($p, 2, '.', '')])->values(),
        ]);
    }
}
