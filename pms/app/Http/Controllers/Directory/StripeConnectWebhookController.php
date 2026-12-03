<?php

namespace App\Http\Controllers\Directory;

use App\Http\Controllers\Controller;
use App\Modules\Payments\GuestPayments;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\PaymentAccounts;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Webhook de Stripe Connect (eventos de las cuentas de los clientes). Llega a
 * un único punto: se enruta al cliente por el id de cuenta (directorio) y se
 * procesa en su contexto. Firma verificada y cada evento una sola vez.
 *
 * Eventos: checkout.session.completed, checkout.session.async_payment_succeeded,
 * account.updated.
 */
class StripeConnectWebhookController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, GuestPayments $payments, PaymentAccounts $accounts): JsonResponse
    {
        $secret = (string) config('services.stripe.connect_webhook_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Webhook no configurado.'], 503);
        }
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret)->toArray();
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return response()->json(['message' => 'Firma no válida.'], 400);
        }

        try {
            DB::connection('directory')->table('stripe_events')->insert(['id' => $event['id'], 'type' => $event['type'], 'processed_at' => now()]);
        } catch (QueryException) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        $tenantId = DB::connection('directory')->table('connected_accounts')->where('stripe_account_id', $event['account'] ?? '')->value('tenant_id');
        $tenant = $tenantId ? Tenant::find($tenantId) : null;
        if (! $tenant) {
            return response()->json(['received' => true, 'ignored' => 'cuenta desconocida']);
        }

        $o = $event['data']['object'];
        $context->run($tenant, function () use ($event, $o, $payments, $accounts) {
            match ($event['type']) {
                'checkout.session.completed', 'checkout.session.async_payment_succeeded' => ($p = GuestPayment::find($o['metadata']['guest_payment_id'] ?? null))
                    && $payments->confirm($p, []),
                'account.updated' => ($a = PaymentAccount::where('stripe_account_id', $o['id'] ?? '')->first()) && $accounts->refreshStripe($a),
                default => null,
            };
        });

        return response()->json(['received' => true, 'duplicate' => false]);
    }
}
