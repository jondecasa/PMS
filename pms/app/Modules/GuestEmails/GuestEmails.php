<?php

namespace App\Modules\GuestEmails;

use App\Modules\GuestEmails\Models\GuestEmailLog;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\GuestEmails\Models\GuestEmailTemplate;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Actions\OnlineCheckin;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Surveys;
use App\Support\Locale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;

/**
 * Emails al huésped: confirmación (al crear la reserva), recordatorio con el
 * check-in online, instrucciones de llegada, petición de reseña y encuesta de
 * satisfacción.
 *
 * Cada alojamiento decide cuáles se envían, cuándo y con qué texto (por
 * idioma). Los textos llevan marcadores como {nombre} o {llegada} que se
 * cambian por los datos de la reserva. Los automáticos se envían una sola vez
 * por reserva; un fallo se reintenta en la siguiente pasada (hasta 3 veces).
 */
class GuestEmails
{
    public const KINDS = ['confirmation', 'reminder', 'arrival', 'review', 'survey'];

    /** Los que se envían después de la salida. */
    public const AFTER_STAY = ['review', 'survey'];

    /** Valores por defecto de cada tipo: días (antes de la llegada o después de la salida) y si va a reservas de canales. */
    public const DEFAULTS = [
        'confirmation' => ['offset_days' => 0, 'include_channels' => false],
        'reminder' => ['offset_days' => 3, 'include_channels' => true],
        'arrival' => ['offset_days' => 1, 'include_channels' => true],
        'review' => ['offset_days' => 1, 'include_channels' => true],
        'survey' => ['offset_days' => 1, 'include_channels' => true],
    ];

    public const MAX_ATTEMPTS = 3;

    /** Marcadores que se pueden usar en los textos. */
    public const PLACEHOLDERS = ['nombre', 'titular', 'codigo', 'alojamiento', 'unidad', 'llegada', 'salida', 'noches', 'personas', 'total', 'pendiente', 'direccion', 'enlace_checkin', 'enlace_resena', 'enlace_encuesta'];

    private static bool $muted = false;

    public function __construct(private OnlineCheckin $online, private FrontDesk $desk, private Surveys $surveys) {}

    /** Ejecuta sin enviar ninguna confirmación automática (p. ej. al regenerar la demo). */
    public static function muted(callable $fn): mixed
    {
        $prev = self::$muted;
        self::$muted = true;
        try {
            return $fn();
        } finally {
            self::$muted = $prev;
        }
    }

    public static function isMuted(): bool
    {
        return self::$muted;
    }

    /** Textos por defecto, en español: son también las claves de traducción. */
    public static function defaultText(string $kind): array
    {
        return match ($kind) {
            'confirmation' => [
                'Reserva confirmada en {alojamiento} ({codigo})',
                "Hola, {nombre}:\n\nTu reserva está confirmada. Estos son los datos:\n\nCódigo: {codigo}\nLlegada: {llegada}\nSalida: {salida} ({noches} noches)\nAlojamiento: {unidad}, {personas} personas\nImporte total: {total}\n\nSi necesitas cualquier cosa, responde a este email.\n\n¡Hasta pronto!\n{alojamiento}",
            ],
            'reminder' => [
                'Tu estancia en {alojamiento} se acerca',
                "Hola, {nombre}:\n\nTe esperamos el {llegada}. Para que al llegar solo tengas que recoger la llave, completa ahora el check-in online (son 2 minutos desde el móvil):\n\n{enlace_checkin}\n\nLa ley nos obliga a registrar a los viajeros. Tus datos se guardan cifrados y solo se usan para ese registro.\n\n{alojamiento}",
            ],
            'arrival' => [
                'Cómo llegar a {alojamiento}',
                "Hola, {nombre}:\n\nTodo listo para tu llegada el {llegada}.\n\nDirección: {direccion}\nEntrada: a partir de las 15:00\nSalida: antes de las 11:00 del {salida}\n\nSi vas a llegar tarde, avísanos respondiendo a este email.\n\n¡Buen viaje!\n{alojamiento}",
            ],
            'review' => [
                '¿Qué tal tu estancia en {alojamiento}?',
                "Hola, {nombre}:\n\nGracias por alojarte con nosotros. Nos ayudaría mucho que dejases tu opinión, es solo un minuto:\n\n{enlace_resena}\n\n¡Esperamos volver a verte!\n{alojamiento}",
            ],
            'survey' => [
                '¿Cómo valoras tu estancia en {alojamiento}?',
                "Hola, {nombre}:\n\nQueremos mejorar y tu opinión nos importa. ¿Nos dices qué tal fue tu estancia? Son unas pocas preguntas, puntuando de 0 a 5:\n\n{enlace_encuesta}\n\nMuchas gracias.\n{alojamiento}",
            ],
        };
    }

    public function rule(string $propertyId, string $kind): GuestEmailRule
    {
        return GuestEmailRule::where('property_id', $propertyId)->where('kind', $kind)->first()
            ?? new GuestEmailRule(['property_id' => $propertyId, 'kind' => $kind, 'enabled' => false, 'send_hour' => 10] + self::DEFAULTS[$kind]);
    }

    /** @return array{subject: string, body: string, custom: bool} */
    public function template(string $propertyId, string $kind, string $locale): array
    {
        $t = GuestEmailTemplate::where('property_id', $propertyId)->where('kind', $kind)->where('locale', $locale)->first();
        if ($t) {
            return ['subject' => $t->subject, 'body' => $t->body, 'custom' => true];
        }
        [$subject, $body] = self::defaultText($kind);

        return ['subject' => __($subject, [], $locale), 'body' => __($body, [], $locale), 'custom' => false];
    }

    /** Idioma de los emails de una reserva. */
    public static function localeOf(Reservation $r): string
    {
        return Locale::valid($r->locale) ?? 'es';
    }

    /**
     * Asunto y texto con los datos de la reserva. Con $preview no se genera el
     * enlace de check-in (generarlo anula el anterior): se pone uno de ejemplo.
     *
     * @return array{subject: string, body: string, checkin_link: bool}
     */
    public function render(Reservation $r, string $kind, ?array $template = null, bool $preview = false): array
    {
        $template ??= $this->template($r->property_id, $kind, self::localeOf($r));
        [$values, $link] = $this->values($r, str_contains($template['body'], '{enlace_checkin}'), $preview, str_contains($template['subject'].$template['body'], '{enlace_encuesta}'));
        $replace = fn (string $text) => strtr($text, collect($values)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => (string) $v])->all());

        return ['subject' => $replace($template['subject']), 'body' => $replace($template['body']), 'checkin_link' => $link];
    }

    /**
     * Valor de cada marcador para una reserva (también para WhatsApp). Solo con
     * $withLink se genera el enlace del check-in online, y solo con $withSurvey
     * el de la encuesta (generarlo anula el anterior).
     *
     * @return array{0: array<string, string>, 1: bool} valores y si lleva un enlace de check-in nuevo
     */
    public function values(Reservation $r, bool $withLink = false, bool $preview = false, bool $withSurvey = false): array
    {
        $locale = self::localeOf($r);
        $r->loadMissing('property', 'unit.unitType');
        $p = $r->property;

        $link = null;
        if ($withLink) {
            $link = match (true) {
                (bool) $r->online_checkin_at => __('(Ya has hecho el check-in online: no tienes que hacer nada más).', [], $locale),
                $preview => url('/checkin/').'/…',
                // Solo reservas por llegar: con el huésped en casa el enlace ya no sirve.
                $r->status === Reservation::CONFIRMED && ! $r->departure->lt(today()) => $this->online->issueLink($r),
                default => '',
            };
        }

        $survey = match (true) {
            ! $withSurvey => '',
            $preview => url('/encuesta/').'/…',
            default => $this->surveys->issueLink($r) ?? '',
        };

        $values = [
            'nombre' => explode(' ', trim($r->holder_name))[0],
            'titular' => $r->holder_name,
            'codigo' => $r->code,
            'alojamiento' => $p->name,
            'unidad' => $r->unit?->unitType?->name ?? $r->unit?->name,
            'llegada' => $this->date($r->arrival, $locale),
            'salida' => $this->date($r->departure, $locale),
            'noches' => (string) $r->nights(),
            'personas' => (string) ($r->adults + (int) $r->children),
            'total' => $this->money($r->total, $locale),
            'pendiente' => $this->money(max(0, (float) $this->desk->balance($r)), $locale),
            'direccion' => implode(', ', array_filter([$p->address, $p->city])),
            'enlace_checkin' => $link ?? '',
            'enlace_resena' => (string) $p->review_url,
            'enlace_encuesta' => $survey,
        ];

        return [array_map('strval', $values), (bool) $link && ! $preview && ! $r->online_checkin_at];
    }

    /** Envía ya un tipo de email a una reserva y lo apunta. */
    public function send(Reservation $r, string $kind, bool $manual = false, ?int $userId = null): GuestEmailLog
    {
        $log = fn (string $status, ?string $subject = null, ?string $error = null) => GuestEmailLog::create([
            'reservation_id' => $r->id, 'kind' => $kind, 'manual' => $manual, 'user_id' => $userId,
            'to' => $r->holder_email, 'subject' => $subject ? mb_substr($subject, 0, 250) : null, 'status' => $status, 'error' => $error,
        ]);

        if (! $r->holder_email) {
            return $log('skipped', null, __('La reserva no tiene email.'));
        }
        if ($kind === 'reminder' && $r->online_checkin_at && ! $manual) {
            return $log('skipped', null, __('El huésped ya hizo el check-in online.'));
        }
        if ($kind === 'survey' && Survey::where('reservation_id', $r->id)->whereNotNull('answered_at')->exists()) {
            return $log('skipped', null, __('El huésped ya contestó la encuesta.'));
        }

        try {
            $msg = $this->render($r, $kind);
            app(\App\Modules\Mail\PropertyMailer::class)->send($r->property_id, $r->holder_email, new GuestMessageMail($msg['subject'], $msg['body'], $r->property->name, $r->property->reply_to));
        } catch (\Throwable $e) {
            report($e);

            return $log('failed', $msg['subject'] ?? null, mb_substr($e->getMessage(), 0, 500));
        }
        if ($msg['checkin_link']) {
            $r->forceFill(['checkin_link_sent_at' => now()])->save();
        }

        return $log('sent', $msg['subject']);
    }

    /** Confirmación automática de una reserva recién creada (si el alojamiento la tiene activada). */
    public function onCreated(Reservation $r): void
    {
        if (self::$muted || $r->status !== Reservation::CONFIRMED) {
            return;
        }
        $rule = $this->rule($r->property_id, 'confirmation');
        if ($rule->enabled && ($rule->include_channels || in_array($r->channel, Reservation::OWN_CHANNELS, true)) && $r->holder_email) {
            $this->send($r, 'confirmation');
        }
    }

    /**
     * Envía los automáticos que tocan en un alojamiento a su hora local. Se puede
     * llamar cada hora: lo ya enviado no se repite y, si se pasó la hora, se
     * envía en la siguiente pasada del mismo día.
     *
     * @return int emails enviados
     */
    public function sendDue(Property $p, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now($p->timezone ?: config('app.timezone'));
        $today = $now->startOfDay();
        $sent = 0;

        foreach (['reminder', 'arrival', 'review', 'survey'] as $kind) {
            $rule = $this->rule($p->id, $kind);
            if (! $rule->enabled || $now->hour < $rule->send_hour) {
                continue;
            }
            foreach ($this->due($p, $kind, $rule, $today)->whereNotNull('holder_email')->get() as $r) {
                if ($this->alreadyDone($r->id, $kind)) {
                    continue;
                }
                if ($this->send($r, $kind)->status === 'sent') {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /** Reservas a las que les toca hoy un tipo de mensaje (email o WhatsApp), según su regla. */
    public function due(Property $p, string $kind, GuestEmailRule $rule, CarbonImmutable $today): Builder
    {
        $q = Reservation::where('property_id', $p->id);
        if (in_array($kind, self::AFTER_STAY, true)) {
            // Las salidas de hace N días (con dos de margen por si el servidor estuvo parado).
            $q->where('status', Reservation::CHECKED_OUT)
                ->whereDate('departure', '>=', $today->subDays($rule->offset_days + 2)->toDateString())
                ->whereDate('departure', '<=', $today->subDays($rule->offset_days)->toDateString());
        } else {
            // Llegadas de aquí a N días: una reserva hecha tarde también lo recibe.
            $q->whereIn('status', $kind === 'arrival' ? Reservation::BLOCKING : [Reservation::CONFIRMED])
                ->whereDate('arrival', '>=', $today->addDays($kind === 'reminder' ? 1 : 0)->toDateString())
                ->whereDate('arrival', '<=', $today->addDays($rule->offset_days)->toDateString());
        }
        if (! $rule->include_channels) {
            $q->whereIn('channel', Reservation::OWN_CHANNELS);
        }

        return $q;
    }

    /** Ya enviado (o descartado), o demasiados fallos. */
    private function alreadyDone(string $reservationId, string $kind): bool
    {
        $logs = GuestEmailLog::where('reservation_id', $reservationId)->where('kind', $kind)->get(['status', 'manual']);

        return $logs->contains(fn ($l) => $l->status === 'sent' || ($l->status === 'skipped' && ! $l->manual))
            || $logs->where('status', 'failed')->where('manual', false)->count() >= self::MAX_ATTEMPTS;
    }

    private function date(\DateTimeInterface $d, string $locale): string
    {
        $c = CarbonImmutable::instance($d)->locale($locale);

        return $locale === 'en' ? $c->isoFormat('dddd, MMMM D, YYYY') : $c->isoFormat('dddd D [de] MMMM [de] YYYY');
    }

    private function money(float|string|null $amount, string $locale): string
    {
        $n = (float) $amount;

        return $locale === 'en' ? '€'.number_format($n, 2, '.', ',') : number_format($n, 2, ',', '.').' €';
    }
}
