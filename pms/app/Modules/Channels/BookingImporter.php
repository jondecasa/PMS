<?php

namespace App\Modules\Channels;

use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\ChannelMapping;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\MoveReservation;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reservas que llegan de las OTAs a través de Channex (altas, cambios y
 * cancelaciones). Cada revisión se procesa y se confirma (ack) a Channex; si
 * falla (p. ej. no queda ninguna unidad libre de esa tipología) no se
 * confirma: queda en el registro como error y se reintenta en cada pasada,
 * así que basta con liberar una unidad para que entre sola.
 *
 * Una reserva de Channex con varias habitaciones crea una reserva por
 * habitación; channel_booking_id = "<booking_id>:<n>".
 */
class BookingImporter
{
    /** Nombre de la OTA en Channex → canal del PMS. */
    private const OTAS = ['booking' => 'booking', 'airbnb' => 'airbnb', 'expedia' => 'expedia'];

    public function __construct(private ChannelManager $manager, private CreateReservation $create, private MoveReservation $move) {}

    /** Descarga y procesa las revisiones pendientes. @return array{ok: int, failed: int} */
    public function pull(ChannelConnection $conn): array
    {
        $api = $this->manager->api();
        $result = ['ok' => 0, 'failed' => 0];
        try {
            $feed = $api->bookingFeed($conn->channex_property_id);
        } catch (ChannelError $e) {
            $conn->forceFill(['last_error' => $e->getMessage()])->save();
            $this->manager->log($conn, 'in', 'feed', 'error', $e->getMessage());

            return ['ok' => 0, 'failed' => 1];
        }

        foreach ($feed as $rev) {
            $kind = 'booking_'.($rev['status'] === 'cancelled' ? 'cancelled' : ($rev['status'] === 'modified' ? 'modified' : 'new'));
            try {
                [$message, $reservationId] = BookingActions::fromChannel(fn () => $this->process($conn, $rev));
                $api->ack($rev['id']);
                $this->manager->log($conn, 'in', $kind, 'ok', $message, $rev, $rev['id'], $reservationId);
                $result['ok']++;
            } catch (ChannelError|UnitNotAvailable|ValidationException $e) {
                $msg = $e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage();
                $this->manager->log($conn, 'in', $kind, 'error', $this->label($rev).': '.$msg, $rev, $rev['id']);
                $result['failed']++;
            }
        }
        $conn->forceFill(['last_pull_at' => now()])->save();

        return $result;
    }

    /** @return array{0: string, 1: ?string} mensaje para el registro e id de la (primera) reserva */
    private function process(ChannelConnection $conn, array $rev): array
    {
        return DB::transaction(function () use ($conn, $rev) {
            $existing = Reservation::where('property_id', $conn->property_id)
                ->where('channel_booking_id', 'like', $rev['booking_id'].':%')->get()->keyBy('channel_booking_id');

            if ($rev['status'] === 'cancelled') {
                $cancelled = 0;
                foreach ($existing as $r) {
                    if ($r->status === Reservation::CONFIRMED) {
                        $r->forceFill(['status' => Reservation::CANCELLED, 'channel_notice' => null])->save();
                        $cancelled++;
                    } elseif ($r->status === Reservation::CHECKED_IN) {
                        throw new ChannelError(__('El canal la ha cancelado, pero el huésped ya está en casa (:code). Revísala a mano.', ['code' => $r->code]));
                    }
                }

                return [trans_choice('{0} :label cancelada (no estaba en el PMS).|{1} :label cancelada.|[2,*] :label cancelada (:count habitaciones).', $cancelled, ['label' => $this->label($rev)]), $existing->first()?->id];
            }

            $first = null;
            $keep = [];
            foreach (array_values($rev['rooms']) as $i => $room) {
                $key = $rev['booking_id'].':'.$i;
                $keep[] = $key;
                $r = $this->upsertRoom($conn, $rev, $room, $key, $existing->get($key), count($rev['rooms']));
                $first ??= $r;
            }
            // Una modificación que quita habitaciones: se cancelan las que sobran.
            foreach ($existing as $key => $r) {
                if (! in_array($key, $keep, true) && $r->status === Reservation::CONFIRMED) {
                    $r->forceFill(['status' => Reservation::CANCELLED])->save();
                }
            }

            $msg = $rev['status'] === 'modified'
                ? __(':label modificada: :holder, del :from al :to.', ['label' => $this->label($rev), 'holder' => $first->holder_name, 'from' => $first->arrival->format('d/m'), 'to' => $first->departure->format('d/m')])
                : __(':label: :holder, del :from al :to (:code).', ['label' => $this->label($rev), 'holder' => $first->holder_name, 'from' => $first->arrival->format('d/m'), 'to' => $first->departure->format('d/m'), 'code' => $first->code]);

            return [$msg, $first->id];
        });
    }

    private function upsertRoom(ChannelConnection $conn, array $rev, array $room, string $key, ?Reservation $current, int $rooms): Reservation
    {
        $typeId = ChannelMapping::where('property_id', $conn->property_id)->where('kind', ChannelMapping::ROOM)
            ->where('channex_id', $room['room_type_id'])->value('unit_type_id');
        if (! $typeId) {
            throw new ChannelError(__('El room type :id de Channex no corresponde a ninguna tipología. Revisa las correspondencias.', ['id' => $room['room_type_id']]));
        }
        $planId = $room['rate_plan_id']
            ? ChannelMapping::where('property_id', $conn->property_id)->where('kind', ChannelMapping::RATE)->where('channex_id', $room['rate_plan_id'])->value('rate_plan_id')
            : null;

        $arrival = CarbonImmutable::parse($room['arrival'])->toDateString();
        $departure = CarbonImmutable::parse($room['departure'])->toDateString();
        $holder = $rev['customer']['name'] ?: __('Huésped de :ota', ['ota' => $rev['ota'] ?: 'Channex']);
        $amount = $rooms === 1 ? $rev['amount'] : $room['amount'];
        $details = [
            'holder_name' => mb_substr($holder, 0, 160),
            'holder_email' => $rev['customer']['email'] ?: null,
            'holder_phone' => $rev['customer']['phone'] ? mb_substr($rev['customer']['phone'], 0, 32) : null,
            'adults' => max(1, (int) $room['adults']),
            'children' => (int) $room['children'],
            'total' => number_format((float) $amount, 2, '.', ''),
            'notes' => $this->notes($rev),
            'locale' => $rev['locale'] ?? null,
        ];

        if ($current && in_array($current->status, Reservation::BLOCKING, true)) {
            $unitId = $current->unit_id;
            $sameType = $current->unit()->value('unit_type_id') === $typeId;
            if (! $sameType || $arrival !== $current->arrival->toDateString() || $departure !== $current->departure->toDateString()) {
                $unitId = $sameType && $this->isFree($current->unit_id, $arrival, $departure, $current->id)
                    ? $current->unit_id
                    : $this->freeUnit($conn, $typeId, $arrival, $departure, $rev, $current->id);
                $current = $this->move->handle($current, $unitId, $arrival, $departure, fromChannel: true);
            }
            $current->fill($details + ['rate_plan_id' => $planId ?? $current->rate_plan_id]);
            $current->forceFill(['ota_collects' => $this->otaCollects($rev), 'channel_notice' => null])->save();

            return $current;
        }

        // Nueva (o una cancelada que el canal reactiva: se crea otra).
        $unitId = $this->freeUnit($conn, $typeId, $arrival, $departure, $rev);
        $r = $this->create->handle($details + [
            'unit_id' => $unitId,
            'arrival' => $arrival,
            'departure' => $departure,
            'channel' => $this->channel($rev['ota']),
            'channel_ref' => $rev['ota_code'],
            'rate_plan_id' => $planId,
            'from_channel' => true,
            'override_restrictions' => true,
        ]);
        if ($current) {
            $current->forceFill(['channel_booking_id' => null, 'channel_notice' => null])->save();
        }
        $r->forceFill(['channel_booking_id' => $key, 'ota_collects' => $this->otaCollects($rev)])->save();

        return $r;
    }

    /** Primera unidad libre de la tipología (sin mantenimiento) o error de overbooking. */
    private function freeUnit(ChannelConnection $conn, string $typeId, string $arrival, string $departure, array $rev, ?string $ignore = null): string
    {
        $unit = Unit::where('property_id', $conn->property_id)->where('unit_type_id', $typeId)->bookable()->orderBy('name')->get()
            ->first(fn (Unit $u) => $this->isFree($u->id, $arrival, $departure, $ignore));
        if (! $unit) {
            $type = \App\Modules\Properties\Models\UnitType::find($typeId)?->name;
            throw new ChannelError(__('Overbooking: no queda ninguna «:type» libre del :from al :to. Libera una unidad y entrará sola.', [
                'type' => $type, 'from' => CarbonImmutable::parse($arrival)->format('d/m'), 'to' => CarbonImmutable::parse($departure)->format('d/m'),
            ]));
        }

        return $unit->id;
    }

    private function isFree(string $unitId, string $arrival, string $departure, ?string $ignore = null): bool
    {
        return ! Reservation::overlapping($unitId, $arrival, $departure)->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists();
    }

    private function channel(string $ota): string
    {
        $ota = strtolower($ota);
        foreach (self::OTAS as $needle => $channel) {
            if (str_contains($ota, $needle)) {
                return $channel;
            }
        }

        return 'other';
    }

    /** Quién cobra la reserva según Channex: true el canal, false el alojamiento, null no se sabe. */
    private function otaCollects(array $rev): ?bool
    {
        return match ($rev['payment_collect'] ?? null) {
            'ota' => true,
            'property' => false,
            default => null,
        };
    }

    private function notes(array $rev): ?string
    {
        $lines = array_filter([
            $rev['notes'] ?? null,
            ($rev['payment_collect'] ?? null) === 'ota' ? __('Pago: lo cobra :ota.', ['ota' => $rev['ota'] ?: __('el canal')]) : null,
        ]);

        return $lines ? mb_substr(implode("\n", $lines), 0, 1000) : null;
    }

    private function label(array $rev): string
    {
        return trim(($rev['ota'] ?: 'Channex').' '.($rev['ota_code'] ?? ''));
    }
}
