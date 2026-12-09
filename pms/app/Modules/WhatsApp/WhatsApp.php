<?php

namespace App\Modules\WhatsApp;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppAccount;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Models\WhatsAppTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp al huésped con la WhatsApp Cloud API de Meta.
 *
 * WhatsApp solo deja escribir primero con plantillas aprobadas por Meta. Cada
 * alojamiento indica qué plantilla usa para cada tipo de mensaje (los mismos
 * que los emails: confirmación, recordatorio, llegada y reseña) y qué
 * marcadores lleva en orden ({{1}} = {nombre}, {{2}} = {llegada}…). Las
 * automáticas salen con el horario de los emails. Si el huésped escribe, se
 * le puede contestar con texto libre durante 24 horas.
 *
 * Sin la API configurada queda el enlace wa.me: abre WhatsApp en el equipo de
 * recepción con el texto del email ya escrito.
 */
class WhatsApp
{
    /** La encuesta de satisfacción va solo por email. */
    public const KINDS = ['confirmation', 'reminder', 'arrival', 'review'];

    /** Horas que WhatsApp deja contestar con texto libre desde el último mensaje del huésped. */
    public const WINDOW_HOURS = 24;

    public const MAX_ATTEMPTS = 3;

    /** Prefijo internacional de los países más habituales (para teléfonos escritos sin él). */
    public const CALLING_CODES = ['ES' => '34', 'PT' => '351', 'FR' => '33', 'IT' => '39', 'DE' => '49', 'GB' => '44', 'IE' => '353', 'AD' => '376', 'NL' => '31', 'BE' => '32', 'CH' => '41', 'US' => '1', 'MX' => '52', 'AR' => '54'];

    /** Orden de los estados de entrega: un aviso atrasado no hace retroceder. */
    private const PROGRESS = ['sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private GuestEmails $emails) {}

    public function account(string $propertyId): ?WhatsAppAccount
    {
        return WhatsAppAccount::where('property_id', $propertyId)->where('active', true)->first();
    }

    public function template(string $propertyId, string $kind): ?WhatsAppTemplate
    {
        return WhatsAppTemplate::where('property_id', $propertyId)->where('kind', $kind)->first();
    }

    /**
     * Teléfono en formato internacional sin «+» (lo que pide WhatsApp), o null
     * si no parece un móvil. Sin prefijo, se toma el del país del alojamiento.
     */
    public static function normalize(?string $raw, string $country = 'ES'): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $digits = preg_replace('/\D/', '', $raw);
        if (str_starts_with($raw, '+')) {
            $number = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $number = substr($digits, 2);
        } else {
            $code = self::CALLING_CODES[strtoupper($country)] ?? '34';
            // El 0 de larga distancia nacional no se marca desde fuera (salvo en Italia).
            $local = $code !== '39' ? ltrim($digits, '0') : $digits;
            $number = str_starts_with($local, $code) && strlen($local) > 10 ? $local : $code.$local;
        }

        return strlen($number) >= 8 && strlen($number) <= 15 ? $number : null;
    }

    public function phone(Reservation $r): ?string
    {
        $r->loadMissing('property');

        return self::normalize($r->holder_phone, $r->property?->country ?? 'ES');
    }

    /** Enlace wa.me con el texto del email de ese tipo (para enviarlo a mano desde WhatsApp). */
    public function link(Reservation $r, string $kind): ?string
    {
        $phone = $this->phone($r);
        if (! $phone) {
            return null;
        }
        $body = $this->emails->render($r, $kind)['body'];
        if (str_contains($body, '/checkin/')) {
            $r->forceFill(['checkin_link_sent_at' => now()])->save();
        }

        return 'https://wa.me/'.$phone.'?text='.rawurlencode($body);
    }

    /** Envía ya la plantilla de un tipo a una reserva y lo apunta. */
    public function send(Reservation $r, string $kind, bool $manual = false, ?int $userId = null): WhatsAppMessage
    {
        $phone = $this->phone($r);
        $log = fn (string $status, ?string $body = null, ?string $error = null, ?string $waId = null) => WhatsAppMessage::create([
            'property_id' => $r->property_id, 'reservation_id' => $r->id, 'direction' => 'out', 'kind' => $kind,
            'manual' => $manual, 'user_id' => $userId, 'phone' => $phone ?? '', 'body' => $body,
            'wa_id' => $waId, 'status' => $status, 'error' => $error,
        ]);

        $account = $this->account($r->property_id);
        $template = $this->template($r->property_id, $kind);
        if (! $account) {
            return $log('skipped', null, __('El alojamiento no tiene WhatsApp configurado.'));
        }
        if (! $template) {
            return $log('skipped', null, __('No hay plantilla de WhatsApp para este mensaje.'));
        }
        if (! $phone) {
            return $log('skipped', null, __('La reserva no tiene un móvil válido.'));
        }
        if ($kind === 'reminder' && $r->online_checkin_at && ! $manual) {
            return $log('skipped', null, __('El huésped ya hizo el check-in online.'));
        }

        $params = $template->params ?? [];
        [$values, $newLink] = $this->emails->values($r, in_array('enlace_checkin', $params, true));
        // WhatsApp no admite parámetros vacíos ni con saltos de línea.
        $texts = array_map(fn ($p) => trim(preg_replace('/\s+/u', ' ', $values[$p] ?? '')) ?: '-', $params);
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $phone,
            'type' => 'template',
            'template' => [
                'name' => $template->name,
                'language' => ['code' => GuestEmails::localeOf($r)],
                'components' => $texts ? [['type' => 'body', 'parameters' => array_map(fn ($t) => ['type' => 'text', 'text' => $t], $texts)]] : [],
            ],
        ];
        $body = $template->name.($texts ? ': '.implode(' · ', $texts) : '');

        [$waId, $error] = $this->post($account, $payload);
        if ($error) {
            return $log('failed', $body, $error);
        }
        if ($newLink) {
            $r->forceFill(['checkin_link_sent_at' => now()])->save();
        }

        return $log('sent', $body, null, $waId);
    }

    /** ¿Se le puede escribir texto libre? (escribió en las últimas 24 horas). */
    public function windowOpen(string $propertyId, ?string $phone): bool
    {
        return $phone && WhatsAppMessage::where('property_id', $propertyId)->where('phone', $phone)->where('direction', 'in')
            ->where('created_at', '>=', now()->subHours(self::WINDOW_HOURS))->exists();
    }

    /** Respuesta con texto libre (solo dentro de las 24 horas). */
    public function sendText(Reservation $r, string $text, ?int $userId = null): WhatsAppMessage
    {
        $phone = $this->phone($r);
        $log = fn (string $status, ?string $error = null, ?string $waId = null) => WhatsAppMessage::create([
            'property_id' => $r->property_id, 'reservation_id' => $r->id, 'direction' => 'out', 'kind' => null,
            'manual' => true, 'user_id' => $userId, 'phone' => $phone ?? '', 'body' => $text,
            'wa_id' => $waId, 'status' => $status, 'error' => $error,
        ]);

        $account = $this->account($r->property_id);
        if (! $account || ! $phone) {
            return $log('skipped', __('El alojamiento no tiene WhatsApp configurado o la reserva no tiene un móvil válido.'));
        }
        if (! $this->windowOpen($r->property_id, $phone)) {
            return $log('skipped', __('Han pasado más de 24 horas desde el último mensaje del huésped: WhatsApp solo deja enviar una plantilla.'));
        }
        [$waId, $error] = $this->post($account, [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $phone,
            'type' => 'text', 'text' => ['body' => $text, 'preview_url' => true],
        ]);

        return $error ? $log('failed', $error) : $log('sent', null, $waId);
    }

    /** Confirmación automática por WhatsApp de una reserva recién creada. */
    public function onCreated(Reservation $r): void
    {
        if (GuestEmails::isMuted() || $r->status !== Reservation::CONFIRMED || ! $r->holder_phone) {
            return;
        }
        $template = $this->template($r->property_id, 'confirmation');
        $rule = $this->emails->rule($r->property_id, 'confirmation');
        if ($template?->enabled && ($rule->include_channels || in_array($r->channel, Reservation::OWN_CHANNELS, true))) {
            $this->send($r, 'confirmation');
        }
    }

    /**
     * Las automáticas que tocan en un alojamiento, con el horario (días y hora)
     * del email del mismo tipo. Lo ya enviado no se repite.
     *
     * @return int mensajes enviados
     */
    public function sendDue(Property $p, ?CarbonImmutable $now = null): int
    {
        if (! $this->account($p->id)) {
            return 0;
        }
        $now ??= CarbonImmutable::now($p->timezone ?: config('app.timezone'));
        $sent = 0;
        foreach (['reminder', 'arrival', 'review'] as $kind) {
            $rule = $this->emails->rule($p->id, $kind);
            if (! $this->template($p->id, $kind)?->enabled || $now->hour < $rule->send_hour) {
                continue;
            }
            foreach ($this->emails->due($p, $kind, $rule, $now->startOfDay())->whereNotNull('holder_phone')->get() as $r) {
                if (! $this->alreadyDone($r->id, $kind) && $this->send($r, $kind)->status === 'sent') {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /**
     * Avisos del webhook de Meta (ya en el contexto del cliente): estados de
     * entrega de lo enviado y mensajes del huésped.
     *
     * @param  array<string, mixed>  $value  entry[].changes[].value
     */
    public function handleWebhook(array $value): void
    {
        $account = WhatsAppAccount::where('phone_number_id', (string) data_get($value, 'metadata.phone_number_id'))->first();
        if (! $account) {
            return;
        }

        foreach ((array) data_get($value, 'statuses', []) as $s) {
            $msg = WhatsAppMessage::where('wa_id', (string) ($s['id'] ?? ''))->first();
            $status = (string) ($s['status'] ?? '');
            if (! $msg || ! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
                continue;
            }
            if ($status === 'failed') {
                $e = $s['errors'][0] ?? [];
                $msg->update(['status' => 'failed', 'error' => mb_substr(trim(($e['title'] ?? '').'. '.data_get($e, 'error_data.details', ''), '. '), 0, 500) ?: null]);
            } elseif ((self::PROGRESS[$status] ?? 0) > (self::PROGRESS[$msg->status] ?? 0)) {
                $msg->update(['status' => $status]);
            }
        }

        foreach ((array) data_get($value, 'messages', []) as $m) {
            $from = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
            if ($from === '' || WhatsAppMessage::where('wa_id', (string) ($m['id'] ?? ''))->exists()) {
                continue;
            }
            $type = (string) ($m['type'] ?? 'text');
            $body = match ($type) {
                'text' => data_get($m, 'text.body'),
                'button' => data_get($m, 'button.text'),
                'interactive' => data_get($m, 'interactive.button_reply.title') ?? data_get($m, 'interactive.list_reply.title'),
                default => null,
            } ?? '['.$type.']';
            WhatsAppMessage::create([
                'property_id' => $account->property_id, 'reservation_id' => $this->reservationFor($account->property_id, $from),
                'direction' => 'in', 'phone' => $from, 'body' => mb_substr((string) $body, 0, 4000),
                'wa_id' => $m['id'] ?? null, 'status' => 'received',
            ]);
        }
    }

    /** A qué reserva va un mensaje del huésped: la del último mensaje que se le envió, o la suya en curso o próxima. */
    private function reservationFor(string $propertyId, string $phone): ?string
    {
        $last = WhatsAppMessage::where('property_id', $propertyId)->where('phone', $phone)->whereNotNull('reservation_id')->latest('created_at')->value('reservation_id');
        if ($last) {
            return $last;
        }
        $country = Property::whereKey($propertyId)->value('country') ?? 'ES';

        return Reservation::where('property_id', $propertyId)->whereNotNull('holder_phone')
            ->where('holder_phone', 'like', '%'.substr($phone, -6))
            ->whereIn('status', [Reservation::CHECKED_IN, Reservation::CONFIRMED, Reservation::PENDING, Reservation::CHECKED_OUT])
            ->where('departure', '>=', today()->subDays(30)->toDateString())
            ->orderByRaw("case status when 'checked_in' then 0 when 'confirmed' then 1 when 'pending' then 2 else 3 end")->orderBy('arrival')
            ->get(['id', 'holder_phone'])
            ->first(fn ($r) => self::normalize($r->holder_phone, $country) === $phone)?->id;
    }

    /** Ya enviado (o descartado), o demasiados fallos. */
    private function alreadyDone(string $reservationId, string $kind): bool
    {
        $logs = WhatsAppMessage::where('reservation_id', $reservationId)->where('direction', 'out')->where('kind', $kind)->get(['status', 'manual']);

        return $logs->contains(fn ($l) => isset(self::PROGRESS[$l->status]) || ($l->status === 'skipped' && ! $l->manual))
            || $logs->where('status', 'failed')->where('manual', false)->count() >= self::MAX_ATTEMPTS;
    }

    /** @return array{0: ?string, 1: ?string} id del mensaje en WhatsApp y error */
    private function post(WhatsAppAccount $account, array $payload): array
    {
        try {
            $res = Http::withToken($account->access_token)->acceptJson()->timeout(15)
                ->post(rtrim((string) config('services.whatsapp.base_url'), '/').'/'.$account->phone_number_id.'/messages', $payload);
        } catch (\Throwable $e) {
            report($e);

            return [null, mb_substr($e->getMessage(), 0, 500)];
        }
        if ($res->failed()) {
            $e = $res->json('error') ?? [];
            $msg = trim(($e['message'] ?? 'HTTP '.$res->status()).(isset($e['error_data']['details']) ? ' ('.$e['error_data']['details'].')' : ''));

            return [null, mb_substr($msg, 0, 500)];
        }

        return [(string) $res->json('messages.0.id'), null];
    }
}
