<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\Models\SavedCard;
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
 *  - Tarjeta guardada: solo si el huésped lo aceptó al pagar (save_card), para
 *    cargos de esa estancia, hasta SAVED_CARD_DAYS días después de la salida y
 *    como mucho lo pendiente de la ficha. Cada cargo se le avisa por email.
 */
class GuestPayments
{
    public const LINK_DAYS = 7;

    /** Días después de la salida en que aún se puede cobrar con la tarjeta guardada. */
    public const SAVED_CARD_DAYS = 60;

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
    public function createLink(Reservation $r, string $amount, string $kind, ?int $userId, bool $saveCard = false): array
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
            'save_card' => $saveCard,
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

            if ($p->save_card && in_array($r['status'], ['paid', 'authorized'], true) && ! empty($r['card']['reference'])) {
                SavedCard::firstOrCreate(['guest_payment_id' => $p->id], [
                    'reservation_id' => $p->reservation_id,
                    'payment_account_id' => $p->payment_account_id,
                    'provider' => $p->provider,
                    'brand' => $r['card']['brand'] ? mb_substr((string) $r['card']['brand'], 0, 20) : null,
                    'last4' => $r['card']['last4'],
                    'exp_month' => $r['card']['exp_month'],
                    'exp_year' => $r['card']['exp_year'],
                    'secret' => json_encode($r['card']['reference']),
                ]);
            }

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

    /** Tarjetas guardadas de la reserva que aún se pueden usar o mostrar (las borradas no). */
    public function savedCards(Reservation $r)
    {
        return SavedCard::where('reservation_id', $r->id)->whereNull('revoked_at')->orderByDesc('created_at')->get();
    }

    /** Por qué no se puede cobrar con la tarjeta (o null si se puede). */
    public function savedCardBlocked(SavedCard $card, Reservation $r): ?string
    {
        return match (true) {
            (bool) $card->revoked_at => __('La tarjeta se borró.'),
            $card->expired() => __('La tarjeta ha caducado.'),
            $r->departure->copy()->addDays(self::SAVED_CARD_DAYS)->lt(today()) => __('Han pasado más de :days días desde la salida.', ['days' => self::SAVED_CARD_DAYS]),
            ! PaymentAccount::whereKey($card->payment_account_id)->where('status', 'active')->exists() => __('La cuenta de cobro con la que se guardó ya no está activa.'),
            default => null,
        };
    }

    /**
     * Cobra con la tarjeta guardada, sin el huésped delante. Un rechazo no es
     * una excepción: queda el cobro como rechazado con su motivo.
     */
    public function chargeSaved(SavedCard $card, string $amount, ?int $userId): GuestPayment
    {
        $payment = DB::transaction(function () use ($card, $amount, $userId) {
            // Bloquea la reserva: dos clics no cobran dos veces.
            $r = Reservation::lockForUpdate()->findOrFail($card->reservation_id);
            $card = SavedCard::with('account.legalEntity')->findOrFail($card->id);
            if ($why = $this->savedCardBlocked($card, $r)) {
                throw new UnitNotAvailable($why);
            }
            $amount = number_format((float) $amount, 2, '.', '');
            if (bccomp($amount, '0.50', 2) < 0) {
                throw new UnitNotAvailable(__('El importe mínimo es 0,50 €.'));
            }
            if (bccomp($amount, $this->desk->balance($r), 2) > 0) {
                throw new UnitNotAvailable(__('El importe supera lo pendiente de la ficha.'));
            }

            $p = GuestPayment::create([
                'reservation_id' => $r->id,
                'payment_account_id' => $card->payment_account_id,
                'provider' => $card->provider,
                'kind' => 'charge',
                'amount' => $amount,
                'description' => 'Cargo reserva '.$r->code,
                'order' => $this->newOrder($card->account),
                'saved_card_id' => $card->id,
                'created_by' => $userId,
            ]);
            $res = $this->provider($card->account)->chargeSaved($p, $card->account, $card->reference());
            if ($res['status'] !== 'paid') {
                $p->forceFill(['status' => 'failed', 'failure_message' => mb_substr((string) ($res['failure'] ?? __('Pago rechazado')), 0, 200)])->save();

                return $p;
            }
            $p->forceFill(['status' => 'paid', 'provider_ref' => $res['provider_ref'] ?? null, 'paid_at' => now(), 'captured_amount' => $amount])->save();
            $this->desk->pay($r, $amount, 'online', $p->id, __('Tarjeta guardada :card', ['card' => $card->label()]));

            return $p;
        });

        if ($payment->status === 'paid') {
            $this->notifyCharge($payment, $card);
        }

        return $payment;
    }

    /** Borra la tarjeta guardada: ya no se podrá cobrar con ella. */
    public function revokeCard(SavedCard $card, ?int $userId): void
    {
        $card->forceFill(['revoked_at' => now(), 'revoked_by' => $userId, 'secret' => null])->save();
    }

    /** Email al huésped con cada cargo hecho con su tarjeta guardada. Un fallo del correo no deshace el cobro. */
    private function notifyCharge(GuestPayment $p, SavedCard $card): void
    {
        $r = Reservation::with('property')->find($p->reservation_id);
        if (! $r?->holder_email) {
            return;
        }
        try {
            app(\App\Modules\Mail\PropertyMailer::class)->send($r->property_id, $r->holder_email,
                new Mail\SavedCardChargeMail($p, $r, $card->label()), $r->locale ?? app()->getLocale());
        } catch (\Throwable $e) {
            report($e);
        }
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
