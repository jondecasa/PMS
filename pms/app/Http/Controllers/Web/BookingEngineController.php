<?php

namespace App\Http\Controllers\Web;

use App\Directory\Models\DirectoryTenant;
use App\Http\Controllers\Controller;
use App\Modules\BookingEngine\BookingDesign;
use App\Modules\BookingEngine\BookingEngine;
use App\Modules\BookingEngine\Models\PromoCode;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Motor de reservas público de cada alojamiento: {cliente}/booking-{slug}.
 * Sin login. El huésped busca, elige, deja sus datos y paga con tarjeta en la
 * página segura de la pasarela; al confirmarse el pago, la reserva entra en el
 * planning y le llega un email.
 */
class BookingEngineController extends Controller
{
    public function __construct(private BookingEngine $engine, private TenantContext $context, private BookingDesign $design) {}

    /** Logo y portada de la página de reservas (públicos, como las fotos de las unidades). */
    public function media(string $property, string $file): HttpResponse
    {
        abort_unless(Str::isUuid($property), 404);
        $p = Property::find($property) ?? abort(404);
        $bytes = $this->design->read($p, $file) ?? abort(404);

        return response($bytes, 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=31536000, immutable', // otra imagen es otro nombre de fichero
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** /booking: si hay un solo alojamiento, directo a él; si hay varios, la lista. */
    public function index(): Response|RedirectResponse
    {
        $properties = Property::where('booking_enabled', true)->orderBy('name')->get(['name', 'city', 'booking_slug']);
        abort_if($properties->isEmpty(), 404);
        if ($properties->count() === 1) {
            return redirect($properties->first()->bookingPath());
        }

        return Inertia::render('Booking', [
            'list' => $properties->map(fn (Property $p) => ['name' => $p->name, 'city' => $p->city, 'path' => $p->bookingPath()]),
            'css' => $this->css(),
        ]);
    }

    /** Club de fidelización que se anuncia en la web: nombre y el mejor descuento. */
    private function club(): ?array
    {
        $loyalty = app(\App\Modules\Loyalty\Loyalty::class);
        $club = $loyalty->club();
        $best = (float) $loyalty->levels()->max('discount_percent');
        if (! $club->enabled || ! $club->show_in_booking || $best <= 0) {
            return null;
        }

        return ['name' => $club->name, 'description' => $club->description, 'best' => (string) $best];
    }

    public function show(Request $request, string $slug): Response
    {
        $p = $this->engine->property($slug) ?? abort(404);
        $q = $request->validate([
            'arrival' => ['nullable', 'date_format:Y-m-d'],
            'departure' => ['nullable', 'date_format:Y-m-d'],
            'adults' => ['nullable', 'integer', 'between:1,20'],
            'children' => ['nullable', 'integer', 'between:0,10'],
            'promo' => ['nullable', 'string', 'max:30'],
        ]);
        // Viene de Google (enlace de reserva de Google Hotel Ads): la reserva lo recordará.
        if ($request->query('src') === \App\Modules\Channels\GoogleHotelAds::SOURCE) {
            $request->session()->put("booking_src.{$p->id}", \App\Modules\Channels\GoogleHotelAds::REF);
        }
        $search = ['arrival' => $q['arrival'] ?? null, 'departure' => $q['departure'] ?? null, 'adults' => (int) ($q['adults'] ?? 2), 'children' => (int) ($q['children'] ?? 0), 'promo' => PromoCode::normalize($q['promo'] ?? null) ?: null];

        $offers = null;
        $error = null;
        $promoError = null;
        $promo = null;
        if ($search['arrival'] && $search['departure']) {
            try {
                $promo = null;
                try {
                    $promo = $this->engine->promo($p, $search['promo'], $search['arrival'], $search['departure']);
                } catch (ValidationException $e) {
                    $promoError = collect($e->errors())->flatten()->first(); // se busca igualmente, sin descuento
                }
                $offers = $this->engine->search($p, $search['arrival'], $search['departure'], $search['adults'], $search['children'], $promo);
            } catch (ValidationException $e) {
                $error = collect($e->errors())->flatten()->first();
            }
        }

        return Inertia::render('Booking', [
            'property' => [
                'name' => $p->name,
                'city' => $p->city,
                'address' => $p->address,
                'path' => $p->bookingPath(),
                'terms' => $p->booking_terms,
                'deposit_percent' => $p->booking_deposit_percent,
                'province' => $p->province,
                'country' => $p->country,
            ],
            'design' => $this->design->public($p),
            'promo' => $promo ? ['code' => $promo->code, 'percent' => (string) $promo->percent] : null,
            'promo_error' => $promoError,
            'has_promos' => $this->engine->hasPromos($p),
            'club' => $this->club(),
            'amenities' => collect(UnitType::AMENITIES)->map(fn ($l) => __($l)),
            'boards' => collect(RatePlan::BOARDS)->map(fn ($l) => __($l)),
            'search' => $search,
            'offers' => $offers,
            'search_error' => $error,
            'payable' => $this->engine->payable($p),
            // Extras del catálogo que el huésped puede añadir (desayuno, parking, cuna...).
            'extras' => $this->engine->extras($p)->map(fn ($x) => [...$x->only('id', 'name', 'description', 'price', 'pricing', 'upsell'), 'image' => $x->imageUrl(), 'max_quantity' => max(1, (int) $x->max_quantity)])->values(),
            'today' => $this->engine->today($p),
            'hold_minutes' => BookingEngine::HOLD_MINUTES,
            'css' => $this->css(),
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        $p = $this->engine->property($slug) ?? abort(404);
        $data = $request->validate([
            'unit_type_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d'],
            'adults' => ['required', 'integer', 'between:1,20'],
            'children' => ['required', 'integer', 'between:0,10'],
            'holder_name' => ['required', 'string', 'min:3', 'max:120'],
            'holder_email' => ['required', 'email', 'max:160'],
            'holder_phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'extras' => ['nullable', 'array', 'max:30'],
            'extras.*' => ['uuid'],
            // Unidades de los extras que se cobran por unidad (botella, cuna…).
            'quantities' => ['nullable', 'array', 'max:30'],
            'quantities.*' => ['integer', 'between:1,20'],
            'rate_plan_id' => ['nullable', 'uuid'],
            'promo_code' => ['nullable', 'string', 'max:30'],
            'accept' => $p->booking_terms ? ['accepted'] : ['nullable'],
        ], [
            'accept.accepted' => __('Tienes que aceptar las condiciones de la reserva.'),
        ]);

        try {
            [, , $token] = $this->engine->book($p, [...$data, 'adults' => (int) $data['adults'], 'children' => (int) $data['children'], 'source' => $request->session()->get("booking_src.{$p->id}")]);
        } catch (UnitNotAvailable $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        return redirect("/pago/{$token}");
    }

    /**
     * CSS propio del cliente (lo pone la plataforma). Va dentro de <style>: se
     * neutraliza cualquier intento de cerrar la etiqueta.
     */
    private function css(): ?string
    {
        $id = $this->context->id();

        return Cache::remember("booking-css:{$id}", 60, function () use ($id) {
            $css = DirectoryTenant::whereKey($id)->value('booking_css');

            return $css ? str_ireplace('</style', '<\/style', $css) : null;
        });
    }
}
