<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Billing\PriceList;
use App\Modules\Sales\DemoRequestMail;
use App\Modules\Sales\LegalInfo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/** Portada del dominio central: qué es Kaku, para quién, precios y petición de demo. */
class LandingController extends Controller
{
    /** Tipos de alojamiento del formulario de demo. */
    public const TYPES = ['hotel' => 'Hotel', 'hostal' => 'Hostal o pensión', 'apartamentos' => 'Apartamentos turísticos', 'rural' => 'Casa rural', 'camping' => 'Camping o albergue', 'grupo' => 'Grupo con varios alojamientos'];

    public function show(): Response
    {
        $list = PriceList::current();

        return Inertia::render('Central/Landing', [
            // La misma tarifa que se cobra: la calculadora y los ejemplos no inventan precios.
            'price_list' => $list->toArray(),
            'examples' => collect([5, 10, 20, 40, 80, 150])->map(fn ($n) => ['units' => $n, 'monthly' => $list->quote($n)->monthly, 'per_unit' => $list->quote($n)->perUnit]),
            // Responsable del tratamiento, para la información básica bajo el formulario.
            'legal_name' => app(LegalInfo::class)->get()['name'],
        ]);
    }

    public function demo(Request $request): RedirectResponse
    {
        // Campo trampa: invisible para personas; si llega relleno, es un robot. Se le dice que ha ido bien.
        if (filled($request->input('website'))) {
            return back()->with('demo_sent', true);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30'],
            'property' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', 'in:'.implode(',', array_keys(self::TYPES))],
            'units' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'message' => ['nullable', 'string', 'max:2000'],
            'privacy' => ['accepted'],
        ], ['privacy.accepted' => __('Necesitamos tu permiso para contestarte.')]);

        Mail::to(config('sales.email'))->send(new DemoRequestMail([
            ...$data,
            'phone' => $data['phone'] ?? null,
            'property' => $data['property'] ?? null,
            'units' => $data['units'] ?? null,
            'message' => $data['message'] ?? null,
            'type_label' => isset($data['type']) ? self::TYPES[$data['type']] : null,
            'locale' => app()->getLocale(),
        ]));

        return back()->with('demo_sent', true);
    }
}
