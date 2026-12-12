<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Channels\BookingActions;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** No presentado y avisos a Booking.com de una reserva; cambios pendientes de hacer en la OTA. */
class ChannelBookingController extends Controller
{
    public function __construct(private BookingActions $actions) {}

    public function noShow(Request $request, Reservation $reservation): RedirectResponse
    {
        $data = $request->validate(['report' => ['nullable', 'boolean'], 'waived_fees' => ['nullable', 'boolean']]);
        $r = $this->actions->noShow($reservation, (bool) ($data['report'] ?? false), (bool) ($data['waived_fees'] ?? false), $request->user()->id);

        return back()->with('success', ($data['report'] ?? false)
            ? __('Reserva :code marcada como no presentada y comunicada a Booking.com.', ['code' => $r->code])
            : __('Reserva :code marcada como no presentada.', ['code' => $r->code]));
    }

    public function invalidCard(Reservation $reservation): RedirectResponse
    {
        $this->actions->invalidCard($reservation);

        return back()->with('success', __('Booking.com pedirá al huésped otra tarjeta. Si no la da a tiempo, podrás cancelar la reserva sin coste.'));
    }

    public function cancelInvalidCard(Request $request, Reservation $reservation): RedirectResponse
    {
        $r = $this->actions->cancelInvalidCard($reservation, $request->user()->id);

        return back()->with('success', __('Reserva :code cancelada aquí y en Booking.com por tarjeta no válida.', ['code' => $r->code]));
    }

    public function resolve(Reservation $reservation): RedirectResponse
    {
        $this->actions->resolve($reservation);

        return back()->with('success', __('Hecho. Se quita el aviso de la reserva :code.', ['code' => $reservation->code]));
    }
}
