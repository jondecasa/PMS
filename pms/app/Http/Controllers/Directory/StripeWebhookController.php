<?php

namespace App\Http\Controllers\Directory;

use App\Http\Controllers\Controller;
use App\Modules\Billing\SubscriptionBilling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Webhook de Stripe (en el directorio, no en una celda: la suscripción es
 * del plano de control). Solo acepta eventos firmados con STRIPE_WEBHOOK_SECRET
 * y procesa cada evento una vez.
 *
 * Eventos a activar en Stripe: checkout.session.completed, invoice.paid,
 * invoice.payment_failed, invoice.voided.
 */
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, SubscriptionBilling $billing): JsonResponse
    {
        $secret = (string) config('services.stripe.webhook_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Webhook no configurado.'], 503);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return response()->json(['message' => 'Firma no válida.'], 400);
        }

        $processed = $billing->handleEvent($event->toArray());

        return response()->json(['received' => true, 'duplicate' => ! $processed]);
    }
}
