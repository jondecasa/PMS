<?php

namespace App\Http\Controllers\Directory;

use App\Http\Controllers\Controller;
use App\Modules\WhatsApp\WhatsApp;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Webhook de WhatsApp (Meta): estados de entrega y mensajes de los huéspedes.
 * Llega a un único punto: se enruta al cliente por el id del número
 * (directorio) y se procesa en su contexto.
 *
 * - GET: verificación al darlo de alta en Meta (hub.verify_token).
 * - POST: firmado con el secreto de la app (X-Hub-Signature-256).
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $token = (string) config('services.whatsapp.verify_token');
        // PHP cambia los puntos de los parámetros por guiones bajos (hub.mode → hub_mode).
        if ($token !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function __invoke(Request $request, TenantContext $context, WhatsApp $whatsapp): JsonResponse
    {
        $secret = (string) config('services.whatsapp.app_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Webhook no configurado.'], 503);
        }
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'Firma no válida.'], 401);
        }

        $handled = 0;
        foreach ((array) $request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $numberId = (string) data_get($value, 'metadata.phone_number_id', '');
                $tenantId = $numberId !== '' ? DB::connection('directory')->table('whatsapp_numbers')->where('phone_number_id', $numberId)->value('tenant_id') : null;
                $tenant = $tenantId ? Tenant::find($tenantId) : null;
                if (! $tenant) {
                    continue;
                }
                $context->run($tenant, fn () => $whatsapp->handleWebhook($value));
                $handled++;
            }
        }

        // Siempre 200: si no, Meta reintenta durante días.
        return response()->json(['received' => true, 'handled' => $handled]);
    }
}
