<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\BookingEngine\BookingDesign;
use App\Modules\BookingEngine\BookingEngine;
use App\Modules\BookingEngine\Models\PromoCode;
use App\Modules\Properties\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Configuración → Motor de reservas: activarlo por alojamiento, su dirección,
 * el pago, las condiciones, el aspecto de la página y los códigos promocionales.
 */
class BookingSettingsController extends Controller
{
    public function __construct(private BookingDesign $design) {}

    public static function data(): array
    {
        $engine = app(BookingEngine::class);
        $design = app(BookingDesign::class);
        $promos = PromoCode::orderBy('code')->get()->groupBy('property_id');

        return [
            'hold_minutes' => BookingEngine::HOLD_MINUTES,
            'fonts' => collect(BookingDesign::FONTS)->map(fn ($l) => __($l)),
            'layouts' => collect(BookingDesign::LAYOUTS)->map(fn ($l) => __($l)),
            'properties' => Property::orderBy('name')->get()->map(fn (Property $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'enabled' => $p->booking_enabled,
                'slug' => $p->booking_slug,
                'url' => url($p->bookingPath()),
                'deposit_percent' => $p->booking_deposit_percent,
                'terms' => $p->booking_terms,
                'payable' => $engine->payable($p),
                'design' => $design->public($p),
                'promos' => ($promos[$p->id] ?? collect())->map->toSettings()->values(),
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

    /** Colores, letra, textos y contacto de la página. */
    public function design(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate(BookingDesign::rules(), [
            'primary.regex' => __('Elige un color válido.'),
            'accent.regex' => __('Elige un color válido.'),
            'background.regex' => __('Elige un color válido.'),
        ]);
        $this->design->save($property, $data);

        return back()->with('success', __('Aspecto de la página de reservas guardado.'));
    }

    public function image(Request $request, Property $property, string $kind): RedirectResponse
    {
        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:15360']], [
            'image.mimes' => __('La imagen tiene que ser JPG, PNG o WebP.'),
            'image.max' => __('La imagen puede ocupar como mucho 15 MB.'),
        ]);
        try {
            $this->design->upload($property, $kind, $request->file('image'));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['image' => $e->getMessage()]);
        }

        return back()->with('success', $kind === 'logo' ? __('Logo guardado.') : __('Imagen de portada guardada.'));
    }

    public function removeImage(Property $property, string $kind): RedirectResponse
    {
        $this->design->remove($property, $kind);

        return back()->with('success', $kind === 'logo' ? __('Logo quitado.') : __('Imagen de portada quitada.'));
    }

    public function storePromo(Request $request, Property $property): RedirectResponse
    {
        $data = $this->promoData($request, $property);
        PromoCode::create([...$data, 'property_id' => $property->id]);

        return back()->with('success', __('Código :code creado.', ['code' => $data['code']]));
    }

    public function updatePromo(Request $request, PromoCode $promo): RedirectResponse
    {
        $promo->update($this->promoData($request, $promo->property, $promo));

        return back()->with('success', __('Código :code guardado.', ['code' => $promo->code]));
    }

    public function destroyPromo(PromoCode $promo): RedirectResponse
    {
        $promo->delete();

        return back()->with('success', __('Código :code borrado.', ['code' => $promo->code]));
    }

    private function promoData(Request $request, Property $property, ?PromoCode $promo = null): array
    {
        $request->merge(['code' => PromoCode::normalize($request->input('code')), 'percent' => str_replace(',', '.', (string) $request->input('percent'))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:30',
                Rule::unique('promo_codes', 'code')->where('tenant_id', $property->tenant_id)->where('property_id', $property->id)->ignore($promo?->id)],
            'percent' => ['required', 'numeric', 'min:1', 'max:90'],
            'stay_from' => ['nullable', 'date_format:Y-m-d'],
            'stay_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:stay_from'],
            'min_nights' => ['nullable', 'integer', 'min:1', 'max:60'],
            'active' => ['required', 'boolean'],
        ], [
            'code.unique' => __('Ya hay un código igual en este alojamiento.'),
        ], [
            'code' => __('código'), 'percent' => __('descuento'), 'stay_to' => __('hasta'), 'stay_from' => __('desde'),
        ]);

        return $data;
    }
}
