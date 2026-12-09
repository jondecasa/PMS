<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Payments\GuestPayments;
use App\Modules\Products\Models\Product;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Actions\OnlineCheckin;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Check-in online del huésped (público, sin login, con enlace secreto).
 * Solo expone lo imprescindible: nombre de pila, fechas, unidad y alojamiento.
 */
class GuestCheckinController extends Controller
{
    public const ETAS = ['12:00-14:00', '14:00-16:00', '16:00-18:00', '18:00-20:00', '20:00-22:00', 'después de 22:00'];

    public function __construct(private OnlineCheckin $online, private FrontDesk $desk, private GuestPayments $payments) {}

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
                'balance' => $this->desk->balance($r),
            ],
            'etas' => self::ETAS,
            // Antes de enviar los datos se pueden añadir extras; después, pagar lo pendiente.
            'extras' => $r->online_checkin_at ? [] : $this->online->extras($r)->map(fn (Product $x) => [
                ...$x->only('id', 'name', 'description', 'price', 'pricing'),
                'amount' => number_format((float) $x->price * $x->quantityForReservation($r), 2, '.', ''),
            ])->values(),
            'can_pay' => $this->payments->accountFor($r) !== null,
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
            'extras' => ['nullable', 'array', 'max:30'],
            'extras.*' => ['uuid'],
        ], [
            'signed.accepted' => 'Falta tu firma.',
            'consent.accepted' => 'Necesitamos tu conformidad para registrar los datos.',
        ]);

        if ($errors = FrontDesk::guestErrors($data['guests'], $r->arrival->toDateString())) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
        $this->online->complete($r, $data['guests'], $data['eta'], $data['extras'] ?? []);

        return back();
    }

    /** Paga lo pendiente de la ficha: crea un enlace de pago y lleva a él. */
    public function pay(string $token): SymfonyResponse
    {
        $r = $this->online->find($token) ?? abort(404);
        $balance = $this->desk->balance($r);
        if (bccomp($balance, '0.50', 2) < 0) {
            return back();
        }
        try {
            [, $payToken] = $this->payments->createLink($r, $balance, 'charge', null);
        } catch (UnitNotAvailable) {
            throw ValidationException::withMessages(['pay' => __('Ahora no se puede pagar online: lo harás en recepción al llegar.')]);
        }

        return Inertia::location(url("/pago/{$payToken}"));
    }
}
