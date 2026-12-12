<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Payments\GuestPayments;
use App\Modules\Payments\Models\GuestPayment;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Página de pago del huésped (pública, con enlace secreto, en el subdominio
 * del alojamiento). Muestra solo lo imprescindible: alojamiento, concepto e
 * importe. El pago se hace en la página de Stripe o de Redsys.
 */
class PublicPaymentController extends Controller
{
    public function __construct(private GuestPayments $payments, private TenantContext $context) {}

    public function show(string $token): Response
    {
        $p = $this->payments->findByToken($token) ?? abort(404);

        return Inertia::render('GuestPay', $this->props($p, $token));
    }

    /** Stripe: redirige a Checkout. Redsys: la página ya trae el formulario firmado. */
    public function start(string $token): SymfonyResponse
    {
        $p = $this->payments->findByToken($token) ?? abort(404);
        $result = $this->payments->start($p, $this->urls($token));

        return isset($result['redirect']) ? Inertia::location($result['redirect']) : back();
    }

    /** Vuelta del navegador (OK o KO): se confirma con la pasarela, nunca con la URL. */
    public function back(Request $request, string $token): Response
    {
        $p = $this->payments->findByToken($token) ?? abort(404);
        $this->payments->confirm($p, $request->query());

        return Inertia::render('GuestPay', $this->props($p->fresh(['account.legalEntity', 'reservation.property']), $token));
    }

    /** Notificación servidor a servidor de Redsys (firmada). */
    public function notify(Request $request, string $token): HttpResponse
    {
        $p = $this->payments->findByToken($token) ?? abort(404);
        $ok = $this->payments->confirm($p, $request->all());

        return response($ok ? 'OK' : 'KO', $ok ? 200 : 400);
    }

    /** Página de pago simulada (solo sin STRIPE_SECRET). */
    public function simulated(Request $request, string $token): SymfonyResponse|Response
    {
        abort_if(config('services.stripe.secret'), 404);
        $p = $this->payments->findByToken($token) ?? abort(404);

        if ($request->isMethod('post')) {
            $this->payments->confirm($p, ['simulated_result' => $request->input('result') === 'ok' ? 'ok' : 'ko']);

            return redirect("/pay/{$token}");
        }

        return Inertia::render('GuestPay', [...$this->props($p, $token), 'simulated' => true]);
    }

    /**
     * Reserva web con el pago rechazado: mientras la unidad siga guardada, el
     * huésped puede volver a intentarlo con un enlace nuevo.
     */
    public function retry(string $token): SymfonyResponse
    {
        $p = $this->payments->findByToken($token) ?? abort(404);
        $r = $p->reservation;
        abort_unless($p->status === 'failed' && $r->channel === 'web' && $r->status === \App\Modules\Reservations\Models\Reservation::PENDING && $r->hold_expires_at?->isFuture(), 404);

        [$new, $newToken] = $this->payments->createLink($r, (string) $p->amount, 'charge', null);
        $new->forceFill(['expires_at' => $r->hold_expires_at, 'description' => $p->description])->save();

        return redirect("/pay/{$newToken}");
    }

    private function urls(string $token): array
    {
        return [
            'ok' => url("/pay/{$token}/ok"),
            'ko' => url("/pay/{$token}/ko"),
            'notify' => url("/pay/{$token}/notification"),
            'simulated' => url("/pay/{$token}/simulated"),
        ];
    }

    private function props(GuestPayment $p, string $token): array
    {
        $r = $p->reservation;
        $expired = $p->status === 'pending' && $p->expires_at?->isPast();

        return [
            'token' => $token,
            'payment' => [
                'kind' => $p->kind,
                'amount' => $p->amount,
                'description' => $p->description,
                'status' => $expired ? 'expired' : $p->status,
                'failure' => $p->failure_message,
                'provider' => $p->provider,
                // El huésped acepta guardar la tarjeta para cargos de la estancia: se le dice antes de pagar.
                'save_card' => (bool) $p->save_card,
            ],
            'merchant' => $p->account?->legalEntity?->name,
            'property' => $r->property->name,
            'first_name' => explode(' ', $r->holder_name)[0],
            'stay' => ['arrival' => $r->arrival->toDateString(), 'departure' => $r->departure->toDateString()],
            // Reserva hecha en el motor web: localizador, plazo para pagar y estado.
            'booking' => $r->channel === 'web' ? [
                'code' => $r->code,
                'status' => $r->status,
                'hold_expires_at' => $r->hold_expires_at?->toIso8601String(),
                'email' => $r->holder_email,
                'room' => $r->unit?->unitType?->name,
                'total' => $r->total,
                'path' => $r->property->bookingPath(),
                // Descuento del club de fidelización aplicado (nivel del socio).
                'club' => $r->loyalty_level ? ['level' => $r->loyalty_level, 'name' => app(\App\Modules\Loyalty\Loyalty::class)->club()->name] : null,
            ] : null,
            // Redsys: formulario firmado para enviar desde el navegador.
            'redsys_form' => $p->provider === 'redsys' && $p->status === 'pending' && ! $expired
                ? $this->payments->start($p, $this->urls($token))['form'] ?? null
                : null,
        ];
    }
}
