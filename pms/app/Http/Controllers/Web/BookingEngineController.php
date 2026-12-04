<?php

namespace App\Http\Controllers\Web;

use App\Directory\Models\DirectoryTenant;
use App\Http\Controllers\Controller;
use App\Modules\BookingEngine\BookingEngine;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
    public function __construct(private BookingEngine $engine, private TenantContext $context) {}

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

    public function show(Request $request, string $slug): Response
    {
        $p = $this->engine->property($slug) ?? abort(404);
        $q = $request->validate([
            'arrival' => ['nullable', 'date_format:Y-m-d'],
            'departure' => ['nullable', 'date_format:Y-m-d'],
            'adults' => ['nullable', 'integer', 'between:1,20'],
            'children' => ['nullable', 'integer', 'between:0,10'],
        ]);
        $search = ['arrival' => $q['arrival'] ?? null, 'departure' => $q['departure'] ?? null, 'adults' => (int) ($q['adults'] ?? 2), 'children' => (int) ($q['children'] ?? 0)];

        $offers = null;
        $error = null;
        if ($search['arrival'] && $search['departure']) {
            try {
                $offers = $this->engine->search($p, $search['arrival'], $search['departure'], $search['adults'], $search['children']);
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
            ],
            'search' => $search,
            'offers' => $offers,
            'search_error' => $error,
            'payable' => $this->engine->payable($p),
            // Extras del catálogo que el huésped puede añadir (desayuno, parking, cuna...).
            'extras' => $this->engine->extras($p)->map(fn ($x) => $x->only('id', 'name', 'description', 'price', 'pricing'))->values(),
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
            'accept' => $p->booking_terms ? ['accepted'] : ['nullable'],
        ], [
            'accept.accepted' => __('Tienes que aceptar las condiciones de la reserva.'),
        ]);

        try {
            [, , $token] = $this->engine->book($p, [...$data, 'adults' => (int) $data['adults'], 'children' => (int) $data['children']]);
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
