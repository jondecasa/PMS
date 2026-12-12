<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Payments\GuestPayments;
use App\Modules\Payments\Mail\GuestPaymentLinkMail;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\SavedCard;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/** Recepción: cobrar con tarjeta (enlace), fianzas, capturas, liberaciones, devoluciones y tarjeta guardada. */
class GuestPaymentController extends Controller
{
    public function __construct(private GuestPayments $payments) {}

    public function store(Request $request, Reservation $reservation, TenantContext $context): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.5', 'max:100000'],
            'kind' => ['required', 'in:charge,preauth'],
            'send' => ['nullable', 'boolean'],
            'save_card' => ['nullable', 'boolean'],
        ]);

        [$payment, $token] = $this->payments->createLink($reservation, (string) $data['amount'], $data['kind'], $request->user()->id, (bool) ($data['save_card'] ?? false));
        $link = url("/pay/{$token}");

        if ($request->boolean('send')) {
            if (! $reservation->holder_email) {
                throw new UnitNotAvailable(__('La reserva no tiene email: copia el enlace y envíalo por otro medio.'));
            }
            app(\App\Modules\Mail\PropertyMailer::class)->send($reservation->property_id, $reservation->holder_email, new GuestPaymentLinkMail($payment, $link, $context->require()->name));

            return back()->with('success', __('Enlace de pago enviado a :holder_email.', ['holder_email' => $reservation->holder_email]))->with('payment_link', $link);
        }

        return back()->with('success', __('Enlace de pago generado.'))->with('payment_link', $link);
    }

    public function capture(Request $request, GuestPayment $payment): RedirectResponse
    {
        $amount = $request->validate(['amount' => ['required', 'numeric', 'min:0.01']])['amount'];
        $this->payments->capture($payment, (string) $amount);

        return back()->with('success', __('Fianza cobrada: :amount.', ['amount' => \App\Support\Money::format($amount)]));
    }

    public function release(GuestPayment $payment): RedirectResponse
    {
        $this->payments->release($payment);

        return back()->with('success', __('Fianza liberada: el huésped recupera el importe retenido.'));
    }

    public function refund(Request $request, GuestPayment $payment): RedirectResponse
    {
        $amount = $request->validate(['amount' => ['required', 'numeric', 'min:0.01']])['amount'];
        $this->payments->refund($payment, (string) $amount);

        return back()->with('success', __('Devolución hecha: :amount.', ['amount' => \App\Support\Money::format($amount)]));
    }

    /** Cobra con la tarjeta que el huésped dejó guardada. */
    public function chargeSaved(Request $request, SavedCard $savedCard): RedirectResponse
    {
        $amount = $request->validate(['amount' => ['required', 'numeric', 'min:0.5', 'max:100000']])['amount'];
        $p = $this->payments->chargeSaved($savedCard, (string) $amount, $request->user()->id);

        return $p->status === 'paid'
            ? back()->with('success', __('Cobrado :amount con :card. El huésped recibe un email con el cargo.', ['amount' => \App\Support\Money::format($p->amount), 'card' => $savedCard->label()]))
            : back()->with('error', __('No se ha podido cobrar: :reason', ['reason' => $p->failure_message]));
    }

    public function revokeCard(Request $request, SavedCard $savedCard): RedirectResponse
    {
        $this->payments->revokeCard($savedCard, $request->user()->id);

        return back()->with('success', __('Tarjeta borrada: ya no se puede cobrar con ella.'));
    }
}
