<?php

namespace App\Http\Controllers\Directory;

use App\Http\Controllers\Controller;
use App\Modules\Channels\BookingImporter;
use App\Modules\Channels\Models\ChannelConnection;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Webhook de Channex (reservas nuevas, modificadas o canceladas). Llega a un
 * único punto: se enruta al cliente por el id de propiedad (directorio) y, en
 * su contexto, se recogen las revisiones pendientes de esa propiedad. El aviso
 * en sí no se usa como dato: la reserva se lee siempre del feed de Channex.
 *
 * Se protege con un secreto compartido en la cabecera X-Channex-Secret (se
 * configura en el webhook de Channex, en «Headers»).
 */
class ChannexWebhookController extends Controller
{
    public function __invoke(Request $request, TenantContext $context, BookingImporter $importer): JsonResponse
    {
        $secret = (string) config('services.channex.webhook_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Webhook no configurado.'], 503);
        }
        if (! hash_equals($secret, (string) $request->header('X-Channex-Secret'))) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        $propertyId = (string) ($request->input('property_id') ?? $request->input('payload.property_id') ?? '');
        $tenantId = DB::connection('directory')->table('channex_properties')->where('channex_property_id', $propertyId)->value('tenant_id');
        $tenant = $tenantId ? Tenant::find($tenantId) : null;
        if (! $tenant) {
            return response()->json(['received' => true, 'ignored' => 'propiedad desconocida']);
        }

        // Mensaje del huésped en la OTA: se trae la conversación de esa reserva.
        $bookingId = (string) ($request->input('payload.booking_id') ?? '');
        if ($request->input('event') === 'message' && $bookingId !== '') {
            $n = $context->run($tenant, fn () => app(\App\Modules\Messaging\Messaging::class)->onOtaWebhook($bookingId));

            return response()->json(['received' => true, 'messages' => $n]);
        }

        $result = $context->run($tenant, function () use ($propertyId, $importer) {
            $conn = ChannelConnection::where('channex_property_id', $propertyId)->where('active', true)->first();

            return $conn ? $importer->pull($conn) : null;
        });

        return response()->json(['received' => true] + ($result ?? ['ignored' => 'desconectada']));
    }
}
