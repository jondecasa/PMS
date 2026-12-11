<?php

namespace App\Modules\Channels;

use App\Modules\Billing\BillingStanding;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\ChannelEvent;
use App\Modules\Channels\Models\ChannelMapping;
use App\Modules\Channels\Models\ChannelPending;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Conexión de un alojamiento con Channex y envío de disponibilidad, precios y
 * restricciones (ARI).
 *
 * Los cambios (reservas, unidades en mantenimiento, tarifas…) no se envían en
 * el momento: se apuntan en channel_pending y `channex:sync` (cada minuto) los
 * agrupa y los manda. Así un cambio de 30 reservas es un solo envío y un fallo
 * de Channex no bloquea la recepción: se reintenta en la siguiente pasada.
 */
class ChannelManager
{
    public function __construct(private ChannexApi $api, private Ari $ari) {}

    public function api(): ChannexApi
    {
        return $this->api;
    }

    /** Días hacia delante que se mantienen al día en Channex. */
    public static function horizon(): int
    {
        return (int) config('services.channex.horizon', 365);
    }

    /**
     * Conecta un alojamiento. Sin id: crea la propiedad en Channex con sus room
     * types y rate plans. Con el id de una propiedad que ya existe en Channex,
     * solo la enlaza: las correspondencias se rellenan a mano.
     */
    public function connect(Property $property, ?string $existingId = null): ChannelConnection
    {
        if (ChannelConnection::where('property_id', $property->id)->exists()) {
            throw new ChannelError(__(':name ya está conectado a Channex.', ['name' => $property->name]));
        }
        $channexId = $existingId ?: $this->api->createProperty([
            'title' => $property->name,
            'currency' => 'EUR',
            'timezone' => $property->timezone ?: config('app.timezone'),
            'city' => $property->city,
            'address' => $property->address,
        ]);

        $conn = ChannelConnection::create(['property_id' => $property->id, 'channex_property_id' => $channexId]);
        // Para enrutar los webhooks de Channex (solo traen el id de propiedad) al cliente correcto.
        DB::connection('directory')->table('channex_properties')->updateOrInsert(
            ['channex_property_id' => $channexId],
            ['tenant_id' => $property->tenant_id, 'cell_id' => config('cells.id'), 'updated_at' => now(), 'created_at' => now()],
        );

        if ($existingId) {
            $this->log($conn, 'out', 'setup', 'ok', __('Enlazado con la propiedad :id de Channex. Falta indicar a qué room type y rate plan corresponde cada tipología.', ['id' => $channexId]));
        } else {
            $created = $this->syncStructure($conn);
            $this->log($conn, 'out', 'setup', 'ok', __('Propiedad creada en Channex con :rooms room types y :rates rate plans.', $created));
        }

        return $conn;
    }

    /**
     * Crea en Channex lo que falte: un room type por tipología con unidades y
     * un rate plan por tipología y plan activo (o uno solo si no hay planes).
     *
     * @return array{rooms: int, rates: int}
     */
    public function syncStructure(ChannelConnection $conn): array
    {
        $created = ['rooms' => 0, 'rates' => 0];
        $maps = ChannelMapping::where('property_id', $conn->property_id)->get();
        $units = Unit::where('property_id', $conn->property_id)->get()->countBy('unit_type_id');
        $plans = RatePlan::where('property_id', $conn->property_id)->where('active', true)->orderByDesc('is_default')->orderBy('sort')->get();

        foreach (UnitType::whereIn('id', $units->keys())->orderBy('name')->get() as $type) {
            if (! ($units[$type->id] ?? 0)) {
                continue;
            }
            $adults = $type->included_guests ?? $type->capacity;
            $room = $maps->first(fn ($m) => $m->kind === ChannelMapping::ROOM && $m->unit_type_id === $type->id);
            if (! $room) {
                $room = ChannelMapping::create([
                    'property_id' => $conn->property_id, 'kind' => ChannelMapping::ROOM, 'unit_type_id' => $type->id,
                    'channex_id' => $this->api->createRoomType($conn->channex_property_id, $type->name, $units[$type->id], $adults),
                ]);
                $created['rooms']++;
            }
            // Un rate plan por plan y por tarifa: la base y la de cada OTA con tarifa propia.
            foreach (\App\Modules\Rates\Tariffs::forChannelManager($conn->property_id) as $tariff) {
                foreach ($plans->isEmpty() ? [null] : $plans as $plan) {
                    $exists = $maps->contains(fn ($m) => $m->kind === ChannelMapping::RATE && $m->unit_type_id === $type->id && $m->rate_plan_id === $plan?->id && ($m->tariff ?? 'base') === $tariff);
                    if (! $exists) {
                        $name = implode(' · ', array_filter([$type->name, $plan?->name, \App\Modules\Rates\Tariffs::CHANNELS[$tariff] ?? null]));
                        ChannelMapping::create([
                            'property_id' => $conn->property_id, 'kind' => ChannelMapping::RATE, 'unit_type_id' => $type->id, 'rate_plan_id' => $plan?->id, 'tariff' => $tariff,
                            'channex_id' => $this->api->createRatePlan($conn->channex_property_id, $room->channex_id, $name, $adults),
                        ]);
                        $created['rates']++;
                    }
                }
            }
        }
        $this->touchAll($conn->property_id);

        return $created;
    }

    /** Guarda (o borra, con id vacío) una correspondencia escrita a mano. */
    public function setMapping(ChannelConnection $conn, string $kind, string $unitTypeId, ?string $ratePlanId, ?string $channexId, string $tariff = 'base'): void
    {
        $q = ChannelMapping::where('property_id', $conn->property_id)->where('kind', $kind)->where('unit_type_id', $unitTypeId)
            ->when($kind === ChannelMapping::RATE, fn ($q) => ($ratePlanId ? $q->where('rate_plan_id', $ratePlanId) : $q->whereNull('rate_plan_id'))->where('tariff', $tariff));
        $channexId = trim((string) $channexId);
        if ($channexId === '') {
            $q->delete();
        } elseif ($m = $q->first()) {
            $m->update(['channex_id' => $channexId]);
        } else {
            ChannelMapping::create([
                'property_id' => $conn->property_id, 'kind' => $kind, 'unit_type_id' => $unitTypeId,
                'rate_plan_id' => $kind === ChannelMapping::RATE ? $ratePlanId : null, 'channex_id' => $channexId,
                'tariff' => $kind === ChannelMapping::RATE ? $tariff : 'base',
            ]);
        }
        $this->touchAll($conn->property_id);
    }

    /** Desconecta: deja de enviar y de recibir. Las reservas importadas se quedan. */
    public function disconnect(ChannelConnection $conn): void
    {
        DB::transaction(function () use ($conn) {
            ChannelMapping::where('property_id', $conn->property_id)->delete();
            ChannelPending::where('property_id', $conn->property_id)->delete();
            $conn->delete();
        });
        DB::connection('directory')->table('channex_properties')->where('channex_property_id', $conn->channex_property_id)->delete();
        $this->log($conn, 'out', 'setup', 'ok', __('Desconectado de Channex.'));
    }

    /**
     * Apunta un cambio para el próximo envío. Barato si el alojamiento no está
     * conectado (una consulta). $kind: availability | rates.
     */
    public function touch(?string $propertyId, string $kind, ?string $from = null, ?string $to = null): void
    {
        if (! $propertyId || ! ChannelConnection::where('property_id', $propertyId)->where('active', true)->exists()) {
            return;
        }
        [$from, $to] = $this->clamp($from, $to);
        if ($from > $to) {
            return; // todo en el pasado: no interesa a los canales
        }
        ChannelPending::create(['property_id' => $propertyId, 'kind' => $kind, 'date_from' => $from, 'date_to' => $to]);
    }

    public function touchAll(string $propertyId): void
    {
        $this->touch($propertyId, 'availability');
        $this->touch($propertyId, 'rates');
    }

    /** Envía lo pendiente. Lo que falla se queda pendiente para la siguiente pasada. @return int envíos hechos */
    public function pushPending(ChannelConnection $conn): int
    {
        $this->syncBillingClosure($conn);
        $rows = ChannelPending::where('property_id', $conn->property_id)->get();
        $sent = 0;
        foreach ($rows->groupBy('kind') as $kind => $group) {
            [$from, $to] = $this->clamp($group->min(fn ($r) => $r->date_from->toDateString()), $group->max(fn ($r) => $r->date_to->toDateString()));
            try {
                if ($from <= $to) {
                    $kind === 'rates' ? $this->pushRates($conn, $from, $to) : $this->pushAvailability($conn, $from, $to);
                    $sent++;
                }
                ChannelPending::whereIn('id', $group->pluck('id'))->delete();
            } catch (ChannelError $e) {
                $this->fail($conn, $kind, $e->getMessage());
            }
        }

        return $sent;
    }

    /**
     * Impago de la suscripción pasado el mes de gracia: la venta se cierra en los
     * canales (disponibilidad 0) y se reabre al pagar. Al cambiar, se reenvía todo el
     * horizonte. Se comprueba en cada pasada de channex:sync (cada minuto).
     */
    private function syncBillingClosure(ChannelConnection $conn): void
    {
        $blocked = app(BillingStanding::class)->blocked();
        if ($blocked === (bool) $conn->closed_for_billing) {
            return;
        }
        $conn->forceFill(['closed_for_billing' => $blocked])->save();
        $this->touch($conn->property_id, 'availability');
        $this->log($conn, 'out', 'availability', 'ok', $blocked
            ? __('Venta cerrada en los canales por impago de la suscripción.')
            : __('Suscripción al día: se vuelve a abrir la venta en los canales.'));
    }

    /** Envía todo el horizonte (botón «Enviar ahora» y al conectar). */
    public function pushAll(ChannelConnection $conn): void
    {
        $this->touchAll($conn->property_id);
        $this->pushPending($conn);
    }

    public function pushAvailability(ChannelConnection $conn, string $from, string $to): void
    {
        $rooms = ChannelMapping::where('property_id', $conn->property_id)->where('kind', ChannelMapping::ROOM)->pluck('channex_id', 'unit_type_id');
        if ($rooms->isEmpty()) {
            return;
        }
        $avail = $this->ari->availability($conn->property, $from, $to);
        $values = [];
        foreach ($rooms as $typeId => $roomTypeId) {
            if ($conn->closed_for_billing) {
                // Cerrado por impago: nada a la venta en todo el rango.
                $values[] = ['room_type_id' => $roomTypeId, 'date_from' => $from, 'date_to' => $to, 'availability' => 0];

                continue;
            }
            foreach (Ari::ranges($avail[$typeId] ?? []) as $r) {
                $values[] = ['room_type_id' => $roomTypeId, 'date_from' => $r['date_from'], 'date_to' => $r['date_to'], 'availability' => $r['value']];
            }
        }
        $this->api->pushAvailability($conn->channex_property_id, $values);
        $conn->forceFill(['last_push_at' => now(), 'last_error' => null])->save();
        $this->log($conn, 'out', 'availability', 'ok', __('Disponibilidad enviada del :from al :to (:n tipologías).', [
            'from' => $this->d($from), 'to' => $this->d($to), 'n' => $rooms->count(),
        ]), ['values' => count($values)]);
    }

    public function pushRates(ChannelConnection $conn, string $from, string $to): void
    {
        $maps = ChannelMapping::with('unitType', 'ratePlan')->where('property_id', $conn->property_id)->where('kind', ChannelMapping::RATE)->get();
        $values = [];
        foreach ($maps as $m) {
            if (! $m->unitType) {
                continue;
            }
            if ($m->rate_plan_id && ! $m->ratePlan) {
                // Plan borrado en el PMS: se cierra la venta de su rate plan en los canales.
                $values[] = ['rate_plan_id' => $m->channex_id, 'date_from' => $from, 'date_to' => $to, 'stop_sell' => true];
                continue;
            }
            $stop = $m->ratePlan && ! $m->ratePlan->active;
            foreach (Ari::ranges($this->ari->rates($conn->property, $m->unitType, $m->ratePlan, $from, $to, $m->tariff ?? 'base')) as $r) {
                $values[] = [
                    'rate_plan_id' => $m->channex_id,
                    'date_from' => $r['date_from'],
                    'date_to' => $r['date_to'],
                    'rate' => $r['value']['rate'],
                    'min_stay_arrival' => $r['value']['min_stay'],
                    'closed_to_arrival' => $r['value']['closed_to_arrival'],
                    'closed_to_departure' => $r['value']['closed_to_departure'],
                    'stop_sell' => $stop,
                ];
            }
        }
        if (! $values) {
            return;
        }
        $this->api->pushRestrictions($conn->channex_property_id, $values);
        $conn->forceFill(['last_push_at' => now(), 'last_error' => null])->save();
        $this->log($conn, 'out', 'rates', 'ok', __('Precios y restricciones enviados del :from al :to (:n tarifas).', [
            'from' => $this->d($from), 'to' => $this->d($to), 'n' => $maps->count(),
        ]), ['values' => count($values)]);
    }

    /**
     * Apunta en el registro. Los errores repetidos (el mismo mensaje seguido) no
     * se duplican: suman un intento.
     */
    public function log(ChannelConnection $conn, string $direction, string $kind, string $status, string $message, ?array $payload = null, ?string $ref = null, ?string $reservationId = null): ChannelEvent
    {
        if ($ref) {
            $event = ChannelEvent::where('ref', $ref)->first();
            if ($event) {
                $event->fill(compact('kind', 'status', 'message') + ['payload' => $payload ?? $event->payload, 'reservation_id' => $reservationId ?? $event->reservation_id]);
                $event->attempts++;
                $event->save();

                return $event;
            }
        } elseif ($status === 'error') {
            $last = ChannelEvent::where('property_id', $conn->property_id)->latest()->first();
            if ($last && $last->status === 'error' && $last->kind === $kind && $last->message === $message) {
                $last->increment('attempts');

                return $last;
            }
        }

        return ChannelEvent::create([
            'property_id' => $conn->property_id, 'direction' => $direction, 'kind' => $kind, 'status' => $status,
            'message' => $message, 'payload' => $payload, 'ref' => $ref, 'reservation_id' => $reservationId,
        ]);
    }

    private function fail(ChannelConnection $conn, string $kind, string $message): void
    {
        $conn->forceFill(['last_error' => $message])->save();
        $this->log($conn, 'out', $kind, 'error', $message);
    }

    /** @return array{0: string, 1: string} rango limitado a [hoy, hoy + horizonte] */
    private function clamp(?string $from, ?string $to): array
    {
        $today = CarbonImmutable::today()->toDateString();
        $last = CarbonImmutable::today()->addDays(self::horizon() - 1)->toDateString();

        return [max($from ?? $today, $today), min($to ?? $last, $last)];
    }

    private function d(string $date): string
    {
        return CarbonImmutable::parse($date)->format('d/m/Y');
    }
}
