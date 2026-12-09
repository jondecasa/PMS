<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\GuestEmails\GuestEmails;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppAccount;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Models\WhatsAppTemplate;
use App\Modules\WhatsApp\WhatsApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** WhatsApp al huésped: número y plantillas de cada alojamiento, y envío desde la reserva. */
class WhatsAppController extends Controller
{
    public function __construct(private WhatsApp $whatsapp) {}

    /** Datos de la pestaña «WhatsApp» de Configuración. */
    public static function data(): array
    {
        $emails = app(GuestEmails::class);

        return [
            'placeholders' => GuestEmails::PLACEHOLDERS,
            'webhook_url' => rtrim((string) config('app.url'), '/').'/directory/webhooks/whatsapp',
            'webhook_ready' => (string) config('services.whatsapp.app_secret') !== '' && (string) config('services.whatsapp.verify_token') !== '',
            'properties' => Property::orderBy('name')->get()->map(function (Property $p) use ($emails) {
                $account = WhatsAppAccount::where('property_id', $p->id)->first();
                $templates = WhatsAppTemplate::where('property_id', $p->id)->get()->keyBy('kind');

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'account' => $account ? [...$account->only('phone_number_id', 'display_phone', 'active')] : null,
                    'kinds' => collect(WhatsApp::KINDS)->map(function (string $kind) use ($templates, $emails, $p) {
                        $t = $templates->get($kind);

                        return [
                            'kind' => $kind,
                            'enabled' => (bool) $t?->enabled,
                            'name' => $t?->name ?? '',
                            'params' => $t?->params ?? [],
                            // Cuándo sale: lo marca el email del mismo tipo.
                            ...$emails->rule($p->id, $kind)->only('offset_days', 'send_hour', 'include_channels'),
                        ];
                    })->values(),
                ];
            }),
        ];
    }

    public function saveAccount(Request $request, Property $property): RedirectResponse
    {
        $account = WhatsAppAccount::where('property_id', $property->id)->first();
        $data = $request->validate([
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'access_token' => [$account ? 'nullable' : 'required', 'string', 'max:1000'],
            'active' => ['boolean'],
        ], ['phone_number_id.regex' => __('El identificador del número son solo cifras (lo da Meta en «Configuración de la API»).')]);

        $token = ($data['access_token'] ?? null) ?: $account?->access_token;
        // Se comprueba con Meta antes de guardar: así se ve enseguida si el token o el número están mal.
        try {
            $res = Http::withToken($token)->acceptJson()->timeout(15)
                ->get(rtrim((string) config('services.whatsapp.base_url'), '/').'/'.$data['phone_number_id'], ['fields' => 'display_phone_number,verified_name']);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['phone_number_id' => __('No se pudo conectar con WhatsApp: :error', ['error' => $e->getMessage()])]);
        }
        if ($res->failed()) {
            throw ValidationException::withMessages(['access_token' => __('WhatsApp no acepta el número o el token: :error', ['error' => $res->json('error.message') ?? 'HTTP '.$res->status()])]);
        }

        $taken = DB::connection('directory')->table('whatsapp_numbers')->where('phone_number_id', $data['phone_number_id'])->first();
        if ($taken && ($taken->tenant_id !== $property->tenant_id || WhatsAppAccount::where('phone_number_id', $data['phone_number_id'])->where('property_id', '!=', $property->id)->exists())) {
            throw ValidationException::withMessages(['phone_number_id' => __('Ese número ya está conectado a otro alojamiento.')]);
        }

        DB::transaction(function () use ($property, $account, $data, $token, $res) {
            if ($account && $account->phone_number_id !== $data['phone_number_id']) {
                DB::connection('directory')->table('whatsapp_numbers')->where('phone_number_id', $account->phone_number_id)->delete();
            }
            WhatsAppAccount::updateOrCreate(['property_id' => $property->id], [
                'phone_number_id' => $data['phone_number_id'],
                'display_phone' => mb_substr((string) $res->json('display_phone_number'), 0, 32) ?: null,
                'access_token' => $token,
                'active' => $data['active'] ?? true,
            ]);
            // Para enrutar el webhook de Meta (solo trae el id del número) al cliente correcto.
            DB::connection('directory')->table('whatsapp_numbers')->updateOrInsert(
                ['phone_number_id' => $data['phone_number_id']],
                ['tenant_id' => $property->tenant_id, 'cell_id' => config('cells.id'), 'updated_at' => now(), 'created_at' => now()],
            );
        });

        return back()->with('success', __('WhatsApp conectado: :phone.', ['phone' => $res->json('display_phone_number') ?? $data['phone_number_id']]));
    }

    public function deleteAccount(Property $property): RedirectResponse
    {
        $account = WhatsAppAccount::where('property_id', $property->id)->firstOrFail();
        DB::connection('directory')->table('whatsapp_numbers')->where('phone_number_id', $account->phone_number_id)->delete();
        $account->delete();

        return back()->with('success', __('WhatsApp desconectado.'));
    }

    public function saveTemplate(Request $request, Property $property, string $kind): RedirectResponse
    {
        abort_unless(in_array($kind, WhatsApp::KINDS, true), 404);
        $data = $request->validate([
            'enabled' => ['boolean'],
            'name' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'params' => ['array', 'max:10'],
            'params.*' => ['string', Rule::in(GuestEmails::PLACEHOLDERS)],
        ], ['name.regex' => __('El nombre de la plantilla va en minúsculas, cifras y guiones bajos, tal como aparece en Meta.')]);

        if (! ($data['name'] ?? null)) {
            if ($request->boolean('enabled')) {
                throw ValidationException::withMessages(['name' => __('Indica el nombre de la plantilla aprobada en Meta.')]);
            }
            WhatsAppTemplate::where('property_id', $property->id)->where('kind', $kind)->delete();

            return back()->with('success', __('Plantilla quitada.'));
        }
        WhatsAppTemplate::updateOrCreate(['property_id' => $property->id, 'kind' => $kind], [
            'enabled' => $request->boolean('enabled'), 'name' => $data['name'], 'params' => array_values($data['params'] ?? []),
        ]);

        return back()->with('success', __('Plantilla de WhatsApp guardada.'));
    }

    /** Datos para la ficha de la reserva. */
    public static function forReservation(Reservation $r): array
    {
        $wa = app(WhatsApp::class);
        $phone = $wa->phone($r);

        return [
            'phone' => $phone,
            'configured' => (bool) $wa->account($r->property_id),
            'templates' => WhatsAppTemplate::where('property_id', $r->property_id)->pluck('kind')->values(),
            'window_open' => $wa->windowOpen($r->property_id, $phone),
            'messages' => WhatsAppMessage::with('user:id,name')->where('reservation_id', $r->id)->orderBy('created_at')->orderBy('id')->get()
                ->map(fn ($m) => [...$m->only('id', 'direction', 'kind', 'manual', 'body', 'status', 'error'), 'user' => $m->user?->name, 'at' => $m->created_at->toIso8601String()]),
        ];
    }

    public function send(Request $request, Reservation $reservation): RedirectResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(WhatsApp::KINDS)]])['kind'];
        $msg = $this->whatsapp->send($reservation, $kind, manual: true, userId: $request->user()->id);

        return $msg->status === 'sent'
            ? back()->with('success', __('WhatsApp enviado al +:phone.', ['phone' => $msg->phone]))
            : back()->with('error', $msg->error ?? __('No se pudo enviar el WhatsApp.'));
    }

    public function reply(Request $request, Reservation $reservation): RedirectResponse
    {
        $text = $request->validate(['text' => ['required', 'string', 'max:4000']])['text'];
        $msg = $this->whatsapp->sendText($reservation, $text, $request->user()->id);

        return $msg->status === 'sent'
            ? back()->with('success', __('Mensaje enviado.'))
            : back()->with('error', $msg->error ?? __('No se pudo enviar el WhatsApp.'));
    }

    /** Enlace wa.me con el texto del email (para enviarlo desde el WhatsApp de recepción). */
    public function link(Request $request, Reservation $reservation): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(WhatsApp::KINDS)]])['kind'];
        $url = $this->whatsapp->link($reservation, $kind);
        abort_unless($url, 422, __('La reserva no tiene un móvil válido.'));

        return response()->json(['url' => $url]);
    }
}
