<?php

namespace App\Modules\Channels;

use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Messaging\Messaging;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lo que el PMS le puede decir al canal de una reserva de OTA y lo que no.
 *
 * Channex solo deja comunicar a la OTA tres cosas, y solo en Booking.com
 * (API de informes): no presentado, tarjeta no válida y cancelación por tarjeta
 * no válida. Cualquier otro cambio hecho en el PMS (fechas, tipología,
 * cancelación, no presentado en otros canales) no llega al canal: se apunta en
 * la reserva (channel_notice) con lo que la OTA aún tiene distinto, para
 * hacerlo a mano en el canal. Se borra al marcarlo como hecho, si se deshace el
 * cambio o al llegar una revisión de la OTA.
 */
class BookingActions
{
    /** Horas de margen tras avisar de tarjeta no válida (12 si se reservó en las 48 h antes de la llegada). */
    public const CARD_WAIT_HOURS = 24;

    public const CARD_WAIT_HOURS_LATE = 12;

    /** Cambios que vienen del canal (o que ya se le han comunicado): no dejan aviso. */
    private static int $fromChannel = 0;

    public function __construct(private ChannelManager $manager) {}

    /** Ejecuta $fn sin apuntar avisos para el canal. */
    public static function fromChannel(callable $fn): mixed
    {
        self::$fromChannel++;
        try {
            return $fn();
        } finally {
            self::$fromChannel--;
        }
    }

    /** Reserva de Booking.com que entró por Channex con el alojamiento conectado: admite los avisos. */
    public function reportable(Reservation $r): bool
    {
        return $r->channel === 'booking' && $this->connection($r) !== null;
    }

    /** Lo que la ficha de la reserva necesita: avisos posibles, plazos y cambios pendientes en el canal. */
    public function forUi(Reservation $r): ?array
    {
        if (! $r->channel_booking_id && ! $r->channel_notice) {
            return $r->status === Reservation::CONFIRMED && $r->arrival->toDateString() <= today()->toDateString()
                ? ['reportable' => false, 'no_show' => ['allowed' => true, 'report' => false], 'invalid_card' => null, 'cancel_invalid_card' => null, 'notice' => null]
                : null;
        }
        $reportable = $this->reportable($r);
        $now = now();
        $confirmed = $r->status === Reservation::CONFIRMED;
        $arrival = CarbonImmutable::parse($r->arrival->toDateString());
        $cancelFrom = $r->card_invalid_at ? $this->cancelFrom($r) : null;

        return [
            'reportable' => $reportable,
            'no_show' => $confirmed && $arrival->lte(today()) ? [
                'allowed' => true,
                // Booking.com admite el aviso desde las 00:00 del día de llegada y durante 48 horas.
                'report' => $reportable && $now->lt($arrival->addDays(2)),
                'report_until' => $reportable ? $arrival->addDays(2)->toIso8601String() : null,
            ] : null,
            // Hasta las 00:00 del día de llegada.
            'invalid_card' => $reportable && $confirmed && ! $r->card_invalid_at && $now->lt($arrival) ? ['allowed' => true] : null,
            'card_invalid_at' => $r->card_invalid_at?->toIso8601String(),
            'cancel_invalid_card' => $reportable && $confirmed && $cancelFrom ? [
                'allowed' => $now->gte($cancelFrom),
                'from' => $cancelFrom->toIso8601String(),
            ] : null,
            'notice' => $r->channel_notice ? [
                'lines' => $this->describe($r),
                'at' => $r->channel_notice['at'] ?? null,
                'by' => $r->channel_notice['by'] ?? null,
            ] : null,
        ];
    }

    /**
     * No presentado. En Booking.com (por Channex y dentro de las 48 horas) se
     * avisa al canal; si no, queda como cambio pendiente de hacer en el canal.
     */
    public function noShow(Reservation $r, bool $report, bool $waivedFees, ?int $userId): Reservation
    {
        if ($r->status !== Reservation::CONFIRMED) {
            throw ValidationException::withMessages(['channel' => __('Solo se puede marcar como no presentada una reserva confirmada.')]);
        }
        if ($r->arrival->toDateString() > today()->toDateString()) {
            throw ValidationException::withMessages(['channel' => __('Aún no es el día de llegada: no se puede marcar como no presentada.')]);
        }
        $ui = $this->forUi($r);
        if ($report && ! ($ui['no_show']['report'] ?? false)) {
            throw ValidationException::withMessages(['channel' => __('Booking.com ya no admite el aviso de no presentado: solo se puede durante las 48 horas desde el día de llegada.')]);
        }
        $apply = function () use ($r, $userId) {
            foreach ($this->siblings($r) as $room) {
                if ($room->status === Reservation::CONFIRMED) {
                    $room->forceFill(['status' => Reservation::NO_SHOW])->save();
                    app(\App\Modules\TouristTax\TouristTax::class)->sync($room, $userId);
                }
            }
        };
        if ($report) {
            $this->report($r, 'no_show', ['no_show_report' => ['waived_fees' => $waivedFees]],
                $waivedFees ? __('No presentado comunicado a Booking.com, sin cobrarle la penalización.') : __('No presentado comunicado a Booking.com.'));
            self::fromChannel(fn () => DB::transaction($apply));
        } else {
            DB::transaction($apply);
        }

        return $r->refresh();
    }

    /** Avisa a Booking.com de que la tarjeta no es válida: el huésped tiene que dar otra. */
    public function invalidCard(Reservation $r): Reservation
    {
        if (! ($this->forUi($r)['invalid_card']['allowed'] ?? false)) {
            throw ValidationException::withMessages(['channel' => __('Solo se puede avisar de una tarjeta no válida en reservas confirmadas de Booking.com, antes del día de llegada.')]);
        }
        $this->report($r, 'invalid_card', [], __('Tarjeta no válida comunicada a Booking.com.'));
        foreach ($this->siblings($r) as $room) {
            $room->forceFill(['card_invalid_at' => now()])->saveQuietly();
        }

        return $r->refresh();
    }

    /** Cancela en Booking.com y en el PMS porque el huésped no ha dado una tarjeta válida a tiempo. */
    public function cancelInvalidCard(Reservation $r, ?int $userId): Reservation
    {
        $ui = $this->forUi($r)['cancel_invalid_card'] ?? null;
        if (! $ui) {
            throw ValidationException::withMessages(['channel' => __('Primero hay que avisar a Booking.com de que la tarjeta no es válida.')]);
        }
        if (! $ui['allowed']) {
            throw ValidationException::withMessages(['channel' => __('El huésped aún tiene tiempo para dar otra tarjeta: se podrá cancelar a partir del :date.', ['date' => CarbonImmutable::parse($ui['from'])->format('d/m H:i')])]);
        }
        $this->report($r, 'cancel_due_invalid_card', [], __('Cancelada en Booking.com por tarjeta no válida.'));
        self::fromChannel(fn () => DB::transaction(function () use ($r, $userId) {
            foreach ($this->siblings($r) as $room) {
                if ($room->status === Reservation::CONFIRMED) {
                    $room->forceFill(['status' => Reservation::CANCELLED, 'channel_notice' => null])->save();
                    app(\App\Modules\TouristTax\TouristTax::class)->sync($room, $userId);
                }
            }
        }));

        return $r->refresh();
    }

    /** El cambio ya está hecho en el canal: se quita el aviso. */
    public function resolve(Reservation $r): void
    {
        $r->forceFill(['channel_notice' => null])->saveQuietly();
    }

    /**
     * Tras guardar una reserva de OTA desde el PMS: apunta lo que el canal aún
     * tiene distinto (o lo quita si ya coincide, p. ej. al deshacer un cambio).
     */
    public function noteChange(Reservation $r): void
    {
        if (self::$fromChannel > 0 || ! $r->channel_booking_id || ! $r->exists || $r->wasRecentlyCreated) {
            return;
        }
        if (! $r->wasChanged(['arrival', 'departure', 'status', 'unit_id'])) {
            return;
        }
        $ota = $r->channel_notice['ota'] ?? [
            'arrival' => CarbonImmutable::parse($r->getOriginal('arrival'))->toDateString(),
            'departure' => CarbonImmutable::parse($r->getOriginal('departure'))->toDateString(),
            'state' => self::state((string) $r->getOriginal('status')),
            'unit_type_id' => Unit::whereKey($r->getOriginal('unit_id'))->value('unit_type_id'),
        ];
        $now = $this->current($r);
        $differs = $ota['state'] !== $now['state']
            || ($now['state'] === 'active' && ($ota['arrival'] !== $now['arrival'] || $ota['departure'] !== $now['departure'] || $ota['unit_type_id'] !== $now['unit_type_id']));

        $notice = $differs ? ['ota' => $ota, 'at' => now()->toIso8601String(), 'by' => auth()->user()?->name] : null;
        if ($notice === null && $r->channel_notice === null) {
            return;
        }
        // Sin volver a guardar el modelo: estamos dentro de su evento «saved» y otros
        // oyentes aún miran wasChanged().
        Reservation::whereKey($r->id)->update(['channel_notice' => $notice ? json_encode($notice) : null]);
        $r->setAttribute('channel_notice', $notice);
        $r->syncOriginalAttribute('channel_notice');
    }

    /** Qué hay que cambiar en el canal, en frases. @return array<int, string> */
    public function describe(Reservation $r): array
    {
        $ota = $r->channel_notice['ota'] ?? null;
        if (! $ota) {
            return [];
        }
        $now = $this->current($r);
        $channel = self::channelName($r->channel);
        $d = fn (string $date) => CarbonImmutable::parse($date)->format('d/m/Y');

        if ($now['state'] !== $ota['state']) {
            return [match ($now['state']) {
                'cancelled' => __('Cancelada aquí, pero en :channel sigue activa: cancélala también en el canal.', ['channel' => $channel]),
                'no_show' => __('Marcada aquí como no presentada: márcala también en :channel.', ['channel' => $channel]),
                default => __('Activa aquí, pero en :channel no lo está: revísala en el canal.', ['channel' => $channel]),
            }];
        }
        $lines = [];
        if ($ota['arrival'] !== $now['arrival'] || $ota['departure'] !== $now['departure']) {
            $lines[] = __('Fechas: en :channel, del :from al :to; aquí, del :new_from al :new_to.', [
                'channel' => $channel, 'from' => $d($ota['arrival']), 'to' => $d($ota['departure']),
                'new_from' => $d($now['arrival']), 'new_to' => $d($now['departure']),
            ]);
        }
        if ($ota['unit_type_id'] !== $now['unit_type_id']) {
            $names = UnitType::whereIn('id', array_filter([$ota['unit_type_id'], $now['unit_type_id']]))->pluck('name', 'id');
            $lines[] = __('Tipología: en :channel, :old; aquí, :new.', ['channel' => $channel, 'old' => $names[$ota['unit_type_id']] ?? '—', 'new' => $names[$now['unit_type_id']] ?? '—']);
        }

        return $lines;
    }

    /** Reservas de OTA con cambios por hacer en el canal (las más recientes primero). */
    public function pending(array $propertyIds): Collection
    {
        return Reservation::with('unit:id,name')->whereIn('property_id', $propertyIds)->whereNotNull('channel_notice')
            ->orderByDesc('updated_at')->limit(50)->get()
            ->map(fn (Reservation $r) => [
                'id' => $r->id, 'code' => $r->code, 'holder' => $r->holder_name, 'channel' => $r->channel, 'channel_ref' => $r->channel_ref,
                'property_id' => $r->property_id, 'unit' => $r->unit?->name, 'lines' => $this->describe($r),
                'at' => $r->channel_notice['at'] ?? null, 'by' => $r->channel_notice['by'] ?? null,
            ]);
    }

    public static function channelName(string $channel): string
    {
        return match ($channel) {
            'booking' => 'Booking.com',
            'airbnb' => 'Airbnb',
            'expedia' => 'Expedia',
            default => __('el canal'),
        };
    }

    /** Estado tal como lo ve el canal: activa, cancelada o no presentada. */
    private static function state(string $status): string
    {
        return match ($status) {
            Reservation::CANCELLED => 'cancelled',
            Reservation::NO_SHOW => 'no_show',
            default => 'active',
        };
    }

    private function current(Reservation $r): array
    {
        return [
            'arrival' => $r->arrival->toDateString(),
            'departure' => $r->departure->toDateString(),
            'state' => self::state($r->status),
            'unit_type_id' => Unit::whereKey($r->unit_id)->value('unit_type_id'),
        ];
    }

    /** Envía el aviso a Channex y lo apunta en el registro. Si falla, error para el formulario. */
    private function report(Reservation $r, string $report, array $body, string $ok): void
    {
        $conn = $this->connection($r);
        if (! $conn || $r->channel !== 'booking') {
            throw ValidationException::withMessages(['channel' => __('Este aviso solo se puede enviar en reservas de Booking.com que llegaron por el channel manager.')]);
        }
        $label = trim('Booking.com '.($r->channel_ref ?? ''));
        try {
            $this->manager->api()->reportBooking(Messaging::bookingId($r), $report, $body);
        } catch (ChannelError $e) {
            $this->manager->log($conn, 'out', $this->kind($report), 'error', $label.': '.$e->getMessage(), $body ?: null, null, $r->id);

            throw ValidationException::withMessages(['channel' => __('Booking.com no lo ha aceptado: :error', ['error' => $e->getMessage()])]);
        }
        $this->manager->log($conn, 'out', $this->kind($report), 'ok', $label.': '.$ok, $body ?: null, null, $r->id);
    }

    /** Tipo en el registro (channel_events.kind, 24 caracteres). */
    private function kind(string $report): string
    {
        return $report === 'cancel_due_invalid_card' ? 'report_cancel_card' : 'report_'.$report;
    }

    private function connection(Reservation $r): ?ChannelConnection
    {
        return $r->channel_booking_id
            ? ChannelConnection::where('property_id', $r->property_id)->where('active', true)->first()
            : null;
    }

    /** Las habitaciones de la misma reserva de la OTA (los avisos son de la reserva entera). */
    private function siblings(Reservation $r): Collection
    {
        $id = Messaging::bookingId($r);

        return $id
            ? Reservation::where('property_id', $r->property_id)->where('channel_booking_id', 'like', $id.':%')->get()
            : collect([$r]);
    }

    /** A partir de cuándo se puede cancelar por tarjeta no válida. */
    private function cancelFrom(Reservation $r): CarbonImmutable
    {
        $arrival = CarbonImmutable::parse($r->arrival->toDateString());
        $late = $r->created_at && $r->created_at->gte($arrival->subHours(48));

        return CarbonImmutable::parse($r->card_invalid_at)->addHours($late ? self::CARD_WAIT_HOURS_LATE : self::CARD_WAIT_HOURS);
    }
}
