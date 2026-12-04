<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\TouristTax\TouristTax;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Tasa turística: reglas de cada alojamiento (configuración) y recálculo en la ficha. */
class TouristTaxController extends Controller
{
    /** @return array<string, mixed> */
    public static function data(): array
    {
        return [
            'regions' => collect(TouristTax::REGIONS)->map(fn ($r) => [...$r, 'label' => __($r['label']), 'concept' => __($r['concept'])]),
            'properties' => Property::orderBy('name')->get()->map(fn (Property $p) => ['id' => $p->id, 'name' => $p->name, 'province' => $p->province, 'tax' => TouristTax::settings($p)]),
        ];
    }

    public function update(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate(TouristTax::rules());
        $data['rate'] = number_format((float) $data['rate'], 2, '.', '');
        $data['low_months'] = array_values(array_unique(array_map('intval', $data['low_months'] ?? [])));
        $data['concept'] = trim($data['concept']);
        $property->forceFill(['tourist_tax' => $data])->save();

        return back()->with('success', __('Tasa turística de :name guardada.', ['name' => $property->name]));
    }

    public function recalc(Request $request, Reservation $reservation): RedirectResponse
    {
        $charge = app(TouristTax::class)->sync($reservation, $request->user()->id);

        return back()->with('success', $charge
            ? __('Tasa turística: :amount.', ['amount' => \App\Support\Money::format((string) $charge->amount)])
            : __('Esta reserva no paga tasa turística.'));
    }
}
