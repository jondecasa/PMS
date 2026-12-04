<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Rates\RateEngine;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Tarifas: presupuesto de una estancia (formulario de reserva) y, para los
 * administradores, planes de tarifa, temporadas y recargo de fin de semana.
 */
class RatesController extends Controller
{
    public function __construct(private RateEngine $rates) {}

    /** Precio de la estancia con cada plan del alojamiento, y restricciones que incumple. */
    public function quote(Request $request, PropertyAccess $access): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
        ]);
        $unit = Unit::with('unitType', 'property')->findOrFail($data['unit_id']);
        $access->assert($request->user(), $unit->property_id);
        $q = fn (?RatePlan $p) => $this->rates->quote($unit, $data['arrival'], $data['departure'], (int) $data['adults'], (int) ($data['children'] ?? 0), $p);

        $plans = $this->rates->plans($unit->property_id);
        $options = $plans->isEmpty()
            ? [['id' => null, 'name' => __('Tarifa base'), 'board' => 'none', 'refundable' => true, 'is_default' => true, ...$q(null)]]
            : $plans->map(fn (RatePlan $p) => [...$p->only('id', 'name', 'board', 'refundable', 'is_default'), ...$q($p)])->values()->all();

        return response()->json([
            'plans' => $options,
            'violations' => $options[0]['violations'],
            'capacity' => $unit->unitType->capacity,
        ]);
    }

    // ---------- configuración (administradores) ----------

    public function updateProperty(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate(['weekend_percent' => ['required', 'numeric', 'min:-50', 'max:200']]);
        $property->update($data);

        return back()->with('success', __('Recargo de fin de semana guardado.'));
    }

    public function storePlan(Request $request): RedirectResponse
    {
        $data = $this->planData($request);
        DB::transaction(function () use ($data) {
            $first = ! RatePlan::where('property_id', $data['property_id'])->exists();
            $plan = RatePlan::create([...$data, 'is_default' => $first || $data['is_default']]);
            $this->keepOneDefault($plan);
        });

        return back()->with('success', __('Plan de tarifa creado.'));
    }

    public function updatePlan(Request $request, RatePlan $plan): RedirectResponse
    {
        $data = $this->planData($request, $plan);
        DB::transaction(function () use ($plan, $data) {
            $plan->update($data);
            $this->keepOneDefault($plan);
        });

        return back()->with('success', __('Plan de tarifa guardado.'));
    }

    public function destroyPlan(RatePlan $plan): RedirectResponse
    {
        if (Reservation::where('rate_plan_id', $plan->id)->exists()) {
            return back()->with('error', __('Hay reservas con este plan: desactívalo en lugar de borrarlo.'));
        }
        DB::transaction(function () use ($plan) {
            $plan->delete();
            if ($plan->is_default && ($next = $this->rates->plans($plan->property_id)->first())) {
                $next->forceFill(['is_default' => true])->save();
            }
        });

        return back()->with('success', __('Plan de tarifa borrado.'));
    }

    public function storeSeason(Request $request): RedirectResponse
    {
        RateSeason::create($this->seasonData($request));

        return back()->with('success', __('Temporada creada.'));
    }

    public function updateSeason(Request $request, RateSeason $season): RedirectResponse
    {
        $season->update($this->seasonData($request, $season));

        return back()->with('success', __('Temporada guardada.'));
    }

    public function destroySeason(RateSeason $season): RedirectResponse
    {
        $season->delete();

        return back()->with('success', __('Temporada borrada.'));
    }

    private function planData(Request $request, ?RatePlan $plan = null): array
    {
        $data = $request->validate([
            'property_id' => [$plan ? 'prohibited' : 'required', 'uuid', $this->owned(Property::class)],
            'name' => ['required', 'string', 'max:80'],
            'board' => ['required', Rule::in(array_keys(RatePlan::BOARDS))],
            'refundable' => ['sometimes', 'nullable', 'boolean'],
            'percent' => ['required', 'numeric', 'min:-90', 'max:500'],
            'per_guest' => ['required', 'numeric', 'min:0', 'max:9999'],
            'is_default' => ['sometimes', 'nullable', 'boolean'],
            'active' => ['sometimes', 'nullable', 'boolean'],
            // Motor de reservas: si se vende en la web, texto para el huésped y días de cancelación gratuita.
            'online' => ['sometimes', 'nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:300'],
            'cancel_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $data['online'] = $request->has('online') ? $request->boolean('online') : true;
        $data['refundable'] = $request->has('refundable') ? $request->boolean('refundable') : true;
        $data['is_default'] = $request->boolean('is_default');
        $data['active'] = $request->has('active') ? $request->boolean('active') : true;
        if ($data['is_default']) {
            $data['active'] = true; // el de por defecto siempre se puede elegir
        }

        return $data;
    }

    /** Solo un plan por defecto por alojamiento, y siempre hay uno si hay planes activos. */
    private function keepOneDefault(RatePlan $plan): void
    {
        if ($plan->is_default) {
            RatePlan::where('property_id', $plan->property_id)->whereKeyNot($plan->id)->update(['is_default' => false]);
        } elseif (! RatePlan::where('property_id', $plan->property_id)->where('is_default', true)->exists()) {
            $this->rates->plans($plan->property_id)->first()?->forceFill(['is_default' => true])->save();
        }
    }

    private function seasonData(Request $request, ?RateSeason $season = null): array
    {
        $data = $request->validate([
            'property_id' => [$season ? 'prohibited' : 'required', 'uuid', $this->owned(Property::class)],
            'unit_type_id' => ['nullable', 'uuid', $this->owned(UnitType::class)],
            'name' => ['required', 'string', 'max:80'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'mode' => ['required', 'in:none,price,percent'],
            'price' => ['required_if:mode,price', 'nullable', 'numeric', 'min:0', 'max:99999'],
            'percent' => ['required_if:mode,percent', 'nullable', 'numeric', 'min:-90', 'max:500'],
            'min_stay' => ['nullable', 'integer', 'min:1', 'max:60'],
            'closed_to_arrival' => ['sometimes', 'nullable', 'boolean'],
            'closed_to_departure' => ['sometimes', 'nullable', 'boolean'],
        ]);

        return [
            ...collect($data)->only('property_id', 'name', 'starts_on', 'ends_on')->all(),
            'unit_type_id' => $data['unit_type_id'] ?? null,
            'min_stay' => $data['min_stay'] ?? null,
            'price' => $data['mode'] === 'price' ? $data['price'] : null,
            'percent' => $data['mode'] === 'percent' ? $data['percent'] : null,
            'closed_to_arrival' => $request->boolean('closed_to_arrival'),
            'closed_to_departure' => $request->boolean('closed_to_departure'),
        ];
    }

    /** Existe en la cuenta del cliente (los modelos ya van filtrados por cliente). */
    private function owned(string $model): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model) {
            if ($value && ! $model::whereKey($value)->exists()) {
                $fail(__('No existe.'));
            }
        };
    }
}
