<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\BookingEngine\BookingEngine;
use App\Modules\Properties\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Configuración → Motor de reservas: activarlo por alojamiento, su dirección, el pago y las condiciones. */
class BookingSettingsController extends Controller
{
    public static function data(): array
    {
        $engine = app(BookingEngine::class);

        return [
            'hold_minutes' => BookingEngine::HOLD_MINUTES,
            'properties' => Property::orderBy('name')->get()->map(fn (Property $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'enabled' => $p->booking_enabled,
                'slug' => $p->booking_slug,
                'url' => url($p->bookingPath()),
                'deposit_percent' => $p->booking_deposit_percent,
                'terms' => $p->booking_terms,
                'payable' => $engine->payable($p),
            ])->values(),
        ];
    }

    public function update(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/',
                Rule::unique('properties', 'booking_slug')->ignore($property->id)->where('tenant_id', $property->tenant_id)],
            'deposit_percent' => ['required', 'integer', 'between:1,100'],
            'terms' => ['nullable', 'string', 'max:5000'],
        ], [
            'slug.regex' => __('Solo minúsculas, números y guiones (p. ej. apartamentos-el-pajar).'),
        ]);
        if ($data['enabled'] && ! app(BookingEngine::class)->payable($property)) {
            return back()->withErrors(['enabled' => __('Para activarlo, el alojamiento necesita una cuenta de cobro activa (pestaña «Cobros a huéspedes»).')]);
        }

        $property->forceFill([
            'booking_enabled' => $data['enabled'],
            'booking_slug' => $data['slug'],
            'booking_deposit_percent' => $data['deposit_percent'],
            'booking_terms' => $data['terms'] ?: null,
        ])->save();

        return back()->with('success', $data['enabled'] ? __('Motor de reservas guardado y activo.') : __('Motor de reservas guardado (desactivado).'));
    }
}
