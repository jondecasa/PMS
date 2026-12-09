<?php

namespace App\Modules\Messaging;

use App\Modules\Channels\ChannelError;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\Mail\MailAlerts;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\PropertyMailer;
use App\Modules\Messaging\Models\ChannelMessage;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bandeja de mensajes con los huéspedes: une, por reserva, WhatsApp, la
 * mensajería de la OTA (Airbnb, Booking.com… vía Channex) y el email, y deja
 * contestar por el canal que esté configurado.
 */
class Messaging
{
    public const CHANNELS = ['whatsapp', 'ota', 'email'];

    public function __construct(private WhatsApp $whatsapp, private ChannexApi $channex, private PropertyMailer $mailer) {}

    /** Id de la reserva en Channex (channel_booking_id es "<booking_id>:<habitación>"). */
    public static function bookingId(Reservation $r): ?string
    {
        return $r->channel_booking_id ? Str::before($r->channel_booking_id, ':') : null;
    }

    /** Por qué canales se le puede escribir y, si no, por qué. */
    public function channels(Reservation $r): array
    {
        $phone = $this->whatsapp->phone($r);
        $wa = (bool) $this->whatsapp->account($r->property_id);
        $ota = $this->otaReady($r);

        return [
            'whatsapp' => [
                'ready' => $wa && $phone && $this->whatsapp->windowOpen($r->property_id, $phone),
                'configured' => $wa,
                'to' => $phone ? '+'.$phone : null,
                'note' => match (true) {
                    ! $wa => __('Conecta WhatsApp en Configuración → WhatsApp.'),
                    ! $phone => __('La reserva no tiene un móvil válido.'),
                    ! $this->whatsapp->windowOpen($r->property_id, $phone) => __('Han pasado más de 24 horas desde el último mensaje del huésped: WhatsApp solo deja enviar una plantilla.'),
                    default => null,
                },
            ],
            'ota' => [
                'ready' => $ota,
                'configured' => $ota,
                'to' => $ota ? $r->channel : null,
                'note' => $ota ? null : __('Solo en reservas que llegan de un canal (Airbnb, Booking.com…) conectado con el channel manager.'),
            ],
            'email' => [
                'ready' => (bool) $r->holder_email,
                'configured' => true,
                'to' => $r->holder_email,
                'note' => $r->holder_email ? null : __('La reserva no tiene email.'),
            ],
        ];
    }

    public function otaReady(Reservation $r): bool
    {
        return self::bookingId($r) !== null
            && ChannelConnection::where('property_id', $r->property_id)->where('active', true)->exists();
    }

    /**
     * Trae de Channex los mensajes de la OTA de una reserva que aún no estén.
     * Como mucho una vez por minuto por reserva salvo que se fuerce (webhook).
     *
     * @return int mensajes nuevos del huésped
     */
    public function pullOta(Reservation $r, bool $force = false): int
    {
        $bookingId = self::bookingId($r);
        if (! $bookingId || ! $this->otaReady($r) || (! $force && ! Cache::add("ota-msgs:{$r->id}", 1, 60))) {
            return 0;
        }
        $new = 0;
        foreach ($this->channex->bookingMessages($bookingId) as $m) {
            if ($m['id'] === '' || $m['sender'] === 'system' || ChannelMessage::where('booking_id', $bookingId)->where('external_id', $m['id'])->exists()) {
                continue;
            }
            $in = $m['sender'] === 'guest';
            $at = Carbon::parse($m['at']);
            ChannelMessage::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'booking_id' => $bookingId, 'external_id' => $m['id'],
                'direction' => $in ? 'in' : 'out', 'body' => $m['body'], 'status' => $in ? 'received' : 'sent',
                'sent_at' => $at, 'read_at' => $in ? null : now(),
            ]);
            if ($in && $at->gt(now()->subDay())) {
                $new++;
                $this->alert($r, $m['body']); // lo antiguo de la primera lectura no avisa
            }
        }

        return $new;
    }

    /** Aviso de Channex de un mensaje nuevo en una reserva (ya en el contexto del cliente). */
    public function onOtaWebhook(string $bookingId): int
    {
        $n = 0;
        foreach (Reservation::where('channel_booking_id', 'like', $bookingId.':%')->orderBy('channel_booking_id')->limit(1)->get() as $r) {
            $n += $this->pullOta($r, force: true);
        }

        return $n;
    }

    /** Envía un mensaje y devuelve el error (null si ha salido). */
    public function send(Reservation $r, string $channel, string $text, ?int $userId, ?string $subject = null): ?string
    {
        return match ($channel) {
            'whatsapp' => (function () use ($r, $text, $userId) {
                $m = $this->whatsapp->sendText($r, $text, $userId);

                return $m->status === 'sent' ? null : ($m->error ?? __('No se pudo enviar el WhatsApp.'));
            })(),
            'ota' => $this->sendOta($r, $text, $userId),
            'email' => $this->sendEmail($r, $text, $userId, $subject),
        };
    }

    private function sendOta(Reservation $r, string $text, ?int $userId): ?string
    {
        if (! $this->otaReady($r)) {
            return $this->channels($r)['ota']['note'];
        }
        $bookingId = self::bookingId($r);
        $row = ['property_id' => $r->property_id, 'reservation_id' => $r->id, 'booking_id' => $bookingId, 'direction' => 'out', 'user_id' => $userId, 'body' => $text, 'sent_at' => now(), 'read_at' => now()];
        try {
            $m = $this->channex->sendBookingMessage($bookingId, $text);
        } catch (ChannelError $e) {
            ChannelMessage::create($row + ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return $e->getMessage();
        }
        ChannelMessage::create(['external_id' => $m['id'] ?: null, 'status' => 'sent'] + $row);

        return null;
    }

    private function sendEmail(Reservation $r, string $text, ?int $userId, ?string $subject): ?string
    {
        if (! $r->holder_email) {
            return __('La reserva no tiene email.');
        }
        $r->loadMissing('property');
        $subject = trim((string) $subject) ?: __('Tu reserva :code en :property', ['code' => $r->code, 'property' => $r->property->name]);
        try {
            $this->mailer->send($r->property_id, $r->holder_email, new GuestMessageMail($subject, $text, $r->property->name, $r->property->reply_to), $r->locale ?: null);
        } catch (\Throwable $e) {
            report($e);

            return __('No se pudo enviar el email: :error', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
        MailMessage::create([
            'property_id' => $r->property_id, 'message_id' => 'out-'.Str::uuid(), 'direction' => 'out', 'user_id' => $userId,
            'from_email' => $this->mailer->account($r->property_id)?->email ?? (string) config('mail.from.address'),
            'from_name' => $r->property->name, 'subject' => $subject, 'body' => $text, 'received_at' => now(), 'read_at' => now(),
            'reservation_id' => $r->id, 'customer_id' => $r->customer_id,
        ]);

        return null;
    }

    /** Conversación de una reserva, por orden. */
    public function thread(Reservation $r): Collection
    {
        $wa = WhatsAppMessage::with('user:id,name')->where('reservation_id', $r->id)->get()->map(fn ($m) => [
            'id' => $m->id, 'channel' => 'whatsapp', 'direction' => $m->direction, 'body' => $m->body ?? '', 'subject' => null,
            'status' => $m->status, 'error' => $m->error, 'user' => $m->user?->name, 'kind' => $m->kind, 'at' => $m->created_at,
        ]);
        $ota = ChannelMessage::with('user:id,name')->where('reservation_id', $r->id)->get()->map(fn ($m) => [
            'id' => $m->id, 'channel' => 'ota', 'direction' => $m->direction, 'body' => (string) $m->body, 'subject' => null,
            'status' => $m->status, 'error' => $m->error, 'user' => $m->user?->name, 'kind' => null, 'at' => $m->sent_at,
        ]);
        $mail = MailMessage::where('reservation_id', $r->id)->get()->map(fn ($m) => [
            'id' => $m->id, 'channel' => 'email', 'direction' => $m->direction, 'body' => (string) $m->body, 'subject' => $m->subject,
            'status' => $m->direction === 'in' ? 'received' : 'sent', 'error' => null, 'user' => $m->user_id ? DB::table('users')->where('id', $m->user_id)->value('name') : null,
            'kind' => null, 'at' => $m->received_at,
        ]);

        return $wa->concat($ota)->concat($mail)->sortBy(fn ($m) => $m['at']->getTimestamp())->values()
            ->map(fn ($m) => ['at' => $m['at']->toIso8601String()] + $m);
    }

    public function markRead(Reservation $r): void
    {
        WhatsAppMessage::where('reservation_id', $r->id)->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);
        ChannelMessage::where('reservation_id', $r->id)->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);
        MailMessage::where('reservation_id', $r->id)->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);
    }

    /**
     * Conversaciones (una por reserva con mensajes), la más reciente primero.
     *
     * @param  string[]  $propertyIds
     */
    public function conversations(array $propertyIds, bool $unreadOnly = false, ?string $search = null, int $limit = 80): Collection
    {
        $stats = collect();
        $sources = [
            'whatsapp' => [WhatsAppMessage::query(), 'created_at'],
            'ota' => [ChannelMessage::query(), 'sent_at'],
            'email' => [MailMessage::query(), 'received_at'],
        ];
        foreach ($sources as $channel => [$q, $at]) {
            $rows = $q->whereNotNull('reservation_id')->whereIn('property_id', $propertyIds)
                ->groupBy('reservation_id')
                ->selectRaw("reservation_id, max({$at}) as last_at, sum(case when direction = 'in' and read_at is null then 1 else 0 end) as unread")
                ->toBase()->get();
            foreach ($rows as $row) {
                $s = $stats->get($row->reservation_id, ['last_at' => null, 'unread' => 0, 'channels' => []]);
                $last = Carbon::parse($row->last_at);
                $s['last_at'] = $s['last_at'] && $s['last_at']->gt($last) ? $s['last_at'] : $last;
                $s['unread'] += (int) $row->unread;
                $s['channels'][] = $channel;
                $stats->put($row->reservation_id, $s);
            }
        }
        if ($unreadOnly) {
            $stats = $stats->filter(fn ($s) => $s['unread'] > 0);
        }
        $reservations = Reservation::with('property:id,name')->whereIn('id', $stats->keys())
            ->when($search, fn ($q) => $q->where(fn ($w) => $w->whereRaw('lower(holder_name) like ?', ['%'.mb_strtolower($search).'%'])->orWhere('code', 'like', '%'.strtoupper($search).'%')))
            ->get(['id', 'code', 'holder_name', 'property_id', 'arrival', 'departure', 'status', 'channel'])->keyBy('id');
        $top = $stats->only($reservations->keys())->sortByDesc(fn ($s) => $s['last_at']->getTimestamp())->take($limit);

        $previews = $this->previews($top->keys()->all());

        return $top->map(fn ($s, $id) => [
            'reservation_id' => $id,
            'code' => $reservations[$id]->code,
            'holder' => $reservations[$id]->holder_name,
            'property' => $reservations[$id]->property->name,
            'arrival' => $reservations[$id]->arrival->toDateString(),
            'departure' => $reservations[$id]->departure->toDateString(),
            'status' => $reservations[$id]->status,
            'ota' => $reservations[$id]->channel,
            'channels' => array_values(array_unique($s['channels'])),
            'unread' => $s['unread'],
            'last_at' => $s['last_at']->toIso8601String(),
            'preview' => $previews[$id] ?? null,
        ])->values();
    }

    /** Último mensaje de cada reserva, para la lista. */
    private function previews(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $all = WhatsAppMessage::whereIn('reservation_id', $ids)->get(['reservation_id', 'direction', 'body', 'created_at'])
            ->map(fn ($m) => [$m->reservation_id, $m->created_at, $m->direction, (string) $m->body, 'whatsapp'])
            ->concat(ChannelMessage::whereIn('reservation_id', $ids)->get(['reservation_id', 'direction', 'body', 'sent_at'])
                ->map(fn ($m) => [$m->reservation_id, $m->sent_at, $m->direction, (string) $m->body, 'ota']))
            ->concat(MailMessage::whereIn('reservation_id', $ids)->get(['reservation_id', 'direction', 'subject', 'body', 'received_at'])
                ->map(fn ($m) => [$m->reservation_id, $m->received_at, $m->direction, $m->subject ?: (string) $m->body, 'email']));

        return $all->groupBy(0)->map(function ($rows) {
            $m = $rows->sortByDesc(fn ($x) => $x[1]->getTimestamp())->first();

            return ['direction' => $m[2], 'text' => Str::limit(preg_replace('/\s+/', ' ', trim($m[3])), 90), 'channel' => $m[4]];
        })->all();
    }

    /** Mensajes del huésped sin leer (para el menú). */
    public function unread(array $propertyIds): int
    {
        return WhatsAppMessage::whereIn('property_id', $propertyIds)->whereNotNull('reservation_id')->where('direction', 'in')->whereNull('read_at')->count()
            + ChannelMessage::whereIn('property_id', $propertyIds)->where('direction', 'in')->whereNull('read_at')->count()
            + MailMessage::whereIn('property_id', $propertyIds)->whereNotNull('reservation_id')->where('direction', 'in')->whereNull('read_at')->count();
    }

    /** Aviso al equipo de un mensaje de la OTA (misma alerta que el email de un huésped). */
    private function alert(Reservation $r, string $body): void
    {
        app(MailAlerts::class)->guestReply(new MailMessage(['from_email' => $r->channel, 'from_name' => $r->holder_name, 'subject' => __('Mensaje en :channel', ['channel' => $r->channel]), 'body' => $body]), $r);
    }
}
