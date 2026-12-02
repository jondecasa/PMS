<?php

namespace App\Modules\Reservations;

use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * Datos del planning de uno o varios alojamientos (vista conjunta) para un
 * rango de fechas. Lo usan la API y la interfaz; el llamante decide qué
 * alojamientos puede ver el usuario.
 */
class PlanningQuery
{
    public const RESERVATION_FIELDS = [
        'id', 'property_id', 'unit_id', 'code', 'arrival', 'departure', 'status', 'channel', 'holder_name',
        'holder_email', 'holder_phone', 'adults', 'children', 'total', 'extras', 'paid', 'notes', 'ses_status', 'ses_reference',
        'online_checkin_at', 'eta',
    ];

    /**
     * @param  array<int, string>  $propertyIds
     * @return array<string, mixed>
     */
    public function get(array $propertyIds, ?string $from, int $days): array
    {
        $from = CarbonImmutable::parse($from ?? now()->toDateString());
        $to = $from->addDays($days);

        $properties = Property::whereIn('id', $propertyIds)
            ->with(['unitTypes' => fn ($q) => $q->orderBy('base_rate'), 'units'])
            ->orderBy('name')
            ->get();

        $reservations = Reservation::whereIn('property_id', $propertyIds)
            ->whereIn('status', [...Reservation::BLOCKING, Reservation::CHECKED_OUT])
            ->between($from->toDateString(), $to->toDateString())
            ->orderBy('arrival')
            ->get(self::RESERVATION_FIELDS);

        return [
            'properties' => $properties->map(fn ($p) => $p->only('id', 'name', 'type', 'timezone', 'currency'))->values(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'unit_types' => $properties->flatMap(fn ($p) => $p->unitTypes)
                ->map(fn ($t) => $t->only('id', 'property_id', 'name', 'capacity', 'base_rate'))->values(),
            'units' => $properties->flatMap(fn ($p) => $p->units)
                ->map(fn ($u) => $u->only('id', 'property_id', 'name', 'unit_type_id', 'housekeeping_status'))->values(),
            'reservations' => $reservations,
        ];
    }
}
