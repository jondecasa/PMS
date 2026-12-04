<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Providers\GuestPaymentProvider;
use App\Modules\Payments\Providers\RedsysProvider;
use App\Modules\Payments\Providers\SimulatedStripeConnect;
use App\Modules\Payments\Providers\StripeConnectProvider;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cobros con tarjeta a huéspedes. El dinero va a la cuenta de la sociedad
 * fiscal del alojamiento; el PMS solo orquesta y apunta en la ficha.
 *
 * Reglas:
 *  - Un pago confirmado se apunta en la ficha UNA vez, aunque lleguen a la
 *    vez la notificación de la pasarela y la vuelta del navegador (bloqueo).
 *  - Nada se da por pagado sin confirmarlo la pasarela (API o firma).
 *  - Devoluciones hasta lo cobrado; capturas hasta lo retenido.
 */
class GuestPayments
{
    public const LINK_DAYS = 7;

    public function __construct(private FrontDesk $desk) {}

    public function provider(PaymentAccount $a): GuestPaymentProvider
    {
        return match ($a->provider) {
            'redsys' => app(RedsysProvider::class),
            'stripe' => self::stripe(),
        };
    }

    public static function stripe(): StripeConnectProvider|SimulatedStripeConnect
    {
        return config('services.stripe.secret')
            ? new StripeConnectProvider(new \Stripe\StripeClient(config('services.stripe.secret')))
            : new SimulatedStripeConnect;
    }

    /** Cuenta de cobro activa de la sociedad del alojamiento de la reserva. */
    /** Cuenta propia del alojamiento si está activa; si no, la general de su sociedad. */
    public function accountFor(Reservation $r): ?PaymentAccount
    {
        $entityId = $r->property()->value('legal_entity_id');

        return PaymentAccount::with('legalEntity')->where('property_id', $r->property_id)->where('status', 'active')->first()
            ?? PaymentAccount::with('legalEntity')->where('legal_entity_id', $entityId)->whereNull('property_id')->where('status', 'active')->first();
    }

    /**
     * Crea un cobro con enlace de pago. Devuelve el pago y el token en claro
     * (solo se guarda su hash).
     *
     * @return array{0: GuestPayment, 1: string}
     */
    public function createLink(Reservation $r, string $amount, string $kind, ?int $userId): array
    {
        $account = $this->accountFor($r) ?? throw new UnitNotAvailable(__('Esta sociedad no tiene cuenta de cobro activa: configúrala en Configuración → Cobros a huéspedes.'));
        if (in_array($r->status, [Reservation::CANCELLED, Reservation::NO_SHOW], true)) {
            throw new UnitNotAvailable(__('No se puede cobrar una reserva cancelada.'));
        }
        $amount = number_format((float) $amount, 2, '.', '');
        if (bccomp($amount, '0.50', 2) < 0) {
            throw new UnitNotAvailable(__('El importe mínimo es 0,50 €.'));
        }
        if ($kind === 'charge' && bccomp($amount, $this->desk->balance($r), 2) > 0) {
            throw new UnitNotAvailable(__('El importe supera lo pendiente de la ficha.'));
        }

        $token = Str::random(48);
        $payment = GuestPayment::create([
            'reservation_id' => $r->id,
            'payment_account_id' => $account->id,
            'provider' => $account->provider,
            'kind' => $kind,
            'amount' => $amount,
            'description' => ($kind === 'preauth' ? 'Fianza' : 'Pago').' reserva '.$r->code,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(self::LINK_DAYS),
            'order' => $this->newOrder($account),
            'created_by' => $userId,
        ]);

        return [$payment, $token];
    }

    public function findByToken(string $token): ?GuestPayment
    {
        return strlen($token) === 48
            ? GuestPayment::with('account.legalEntity', 'reservation.property')->where('token_hash', hash('sha256', $token))->first()
            : null;
    }

    /** @param  array{ok: string, ko: string, notify: string, simulated?: string}  $urls */
    public function start(GuestPayment $p, array $urls): array
    {
        if ($p->status !== 'pending' || $p->expires_at?->isPast()) {
            throw new UnitNotAvailable(__('Este enlace de pago ya no está disponible.'));
        }
        $result = $this->provider($p->account)->start($p, $p->account, $urls);
        if (isset($result['checkout_ref'])) {
            $p->forceFill(['checkout_ref' => $result['checkout_ref']])->save();
        }

        return $result;
    }

    /**
     * Confirma con la pasarela y apunta en la ficha. Idempotente y a prueba de
     * confirmaciones simultáneas. Devuelve false si la confirmación no es válida.
     */
    public function confirm(GuestPayment $payment, array $input): bool
    {
        return DB::transaction(function () use ($payment, $input) {
            $p = GuestPayment::with('account.legalEntity')->lockForUpdate()->findOrFail($payment->id);
            if (in_array($p->status, ['paid', 'authorized', 'released'], true)) {
                return true; // ya confirmado antes
            }

            $r = $this->provider($p->account)->confirm($p, $p->account, $input);
            if ($r['status'] === 'invalid') {
                return false;
            }
            if ($r['status'] === 'pending') {
                return true;
            }

            $p->forceFill([
                'status' => $r['status'],
                'provider_ref' => $r['provider_ref'] ?? $p->provider_ref,
                'failure_message' => $r['failure'] ?? null,
                'paid_at' => $r['status'] === 'paid' ? now() : null,
                'captured_amount' => $r['status'] === 'paid' ? $p->amount : $p->captured_amount,
            ])->save();

            if ($r['status'] === 'paid') {
                $reservation = Reservation::lockForUpdate()->findOrFail($p->reservation_id);
                $this->desk->pay($reservation, (string) $p->amount, 'online', $p->id);
                // Reserva del motor web: el pago la confirma.
                app(\App\Modules\BookingEngine\BookingEngine::class)->paid($reservation, $p);
            }

            return true;
        });
    }

    /** Cobra (todo o parte de) una fianza retenida. */
    public function capture(GuestPayment $payment, string $amount): GuestPayment
    {
        return DB::transaction(function () use ($payment, $amount) {
            $p = GuestPayment::with('account')->lockForUpdate()->findOrFail($payment->id);
            $amount = number_format((float) $amount, 2, '.', '');
            if ($p->kind !== 'preauth' || $p->status !== 'authorized') {
                throw new UnitNotAvailable(__('Solo se puede cobrar una fianza retenida.'));
            }
            if (bccomp($amount, '0', 2) <= 0 || bccomp($amount, (string) $p->amount, 2) > 0) {
                throw new UnitNotAvailable(__('El importe a cobrar debe estar entre 0 y lo retenido.'));
            }

            $this->provider($p->account)->capture($p, $p->account, $amount);
            $p->forceFill(['status' => 'paid', 'captured_amount' => $amount, 'paid_at' => now()])->save();
            $this->desk->pay(Reservation::lockForUpdate()->findOrFail($p->reservation_id), $amount, 'online', $p->id);

            return $p;
        });
    }

    public function release(GuestPayment $payment): GuestPayment
    {
        return DB::transaction(function () use ($payment) {
            $p = GuestPayment::with('account')->lockForUpdate()->findOrFail($payment->id);
            if ($p->kind !== 'preauth' || $p->status !== 'authorized') {
                throw new UnitNotAvailable(__('Solo se puede liberar una fianza retenida.'));
            }
            $this->provider($p->account)->release($p, $p->account);
            $p->forceFill(['status' => 'released'])->save();

            return $p;
        });
    }

    public function refund(GuestPayment $payment, string $amount): GuestPayment
    {
        return DB::transaction(function () use ($payment, $amount) {
            $p = GuestPayment::with('account')->lockForUpdate()->findOrFail($payment->id);
            $amount = number_format((float) $amount, 2, '.', '');
            if ($p->status !== 'paid' || bccomp($amount, '0', 2) <= 0 || bccomp($amount, $p->netCollected(), 2) > 0) {
                throw new UnitNotAvailable(__('Solo se puede devolver hasta lo cobrado (:amount).', ['amount' => \App\Support\Money::format($p->netCollected())]));
            }

            $this->provider($p->account)->refund($p, $p->account, $amount);
            $p->forceFill(['refunded_amount' => bcadd((string) $p->refunded_amount, $amount, 2)])->save();
            $this->desk->pay(Reservation::lockForUpdate()->findOrFail($p->reservation_id), '-'.$amount, 'online', $p->id, __('Devolución'));

            return $p;
        });
    }

    /** Número de pedido Redsys: 12 caracteres, los 4 primeros numéricos, único por cuenta. */
    private function newOrder(PaymentAccount $a): string
    {
        do {
            $order = now()->format('ymd').strtoupper(Str::random(6));
        } while (GuestPayment::where('payment_account_id', $a->id)->where('order', $order)->exists());

        return $order;
    }
}
