<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Actions\OnlineCheckin;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Check-in online del huésped (público, sin login, con enlace secreto).
 * Solo expone lo imprescindible: nombre de pila, fechas, unidad y alojamiento.
 */
class GuestCheckinController extends Controller
{
    public const ETAS = ['12:00-14:00', '14:00-16:00', '16:00-18:00', '18:00-20:00', '20:00-22:00', 'después de 22:00'];

    public function __construct(private OnlineCheckin $online) {}

    public function show(string $token, TenantContext $context): Response
    {
        $r = $this->online->find($token) ?? abort(404);

        return Inertia::render('GuestCheckin', [
            'token' => $token,
            'property' => $context->require()->name,
            'reservation' => [
                'first_name' => explode(' ', $r->holder_name)[0],
                'arrival' => $r->arrival->toDateString(),
                'departure' => $r->departure->toDateString(),
                'unit' => $r->unit->name,
                'adults' => $r->adults,
                'completed' => (bool) $r->online_checkin_at,
                'eta' => $r->eta,
            ],
            'etas' => self::ETAS,
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $r = $this->online->find($token) ?? abort(404);

        $data = $request->validate([
            ...FrontDesk::guestRules(),
            'guests' => ['required', 'array', 'min:1', 'max:'.max(1, $r->adults + $r->children)],
            'eta' => ['required', 'in:'.implode(',', self::ETAS)],
            'signed' => ['accepted'],
            'consent' => ['accepted'],
        ], [
            'signed.accepted' => 'Falta tu firma.',
            'consent.accepted' => 'Necesitamos tu conformidad para registrar los datos.',
        ]);

        if ($errors = FrontDesk::guestErrors($data['guests'], $r->arrival->toDateString())) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
        $this->online->complete($r, $data['guests'], $data['eta']);

        return back();
    }
}
