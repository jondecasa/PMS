<?php

namespace App\Modules\Reservations;

use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;

/** Datos del planning de un alojamiento para un rango de fechas. Lo usan la API y la interfaz. */
class PlanningQuery
{
    public const RESERVATION_FIELDS = [
        'id', 'unit_id', 'code', 'arrival', 'departure', 'status', 'channel', 'holder_name',
        'holder_email', 'holder_phone', 'adults', 'children', 'total', 'extras', 'paid', 'notes', 'ses_status', 'ses_reference',
        'online_checkin_at', 'eta',
    ];

    /** @return array<string, mixed> */
    public function get(?string $propertyId, ?string $from, int $days): array
    {
        $property = $propertyId ? Property::findOrFail($propertyId) : Property::orderBy('name')->firstOrFail();
        $from = CarbonImmutable::parse($from ?? now()->toDateString());
        $to = $from->addDays($days);

        $property->load(['unitTypes' => fn ($q) => $q->orderBy('base_rate'), 'units']);

        $reservations = Reservation::where('property_id', $property->id)
            ->whereIn('status', [...Reservation::BLOCKING, Reservation::CHECKED_OUT])
            ->between($from->toDateString(), $to->toDateString())
            ->orderBy('arrival')
            ->get(self::RESERVATION_FIELDS);

        return [
            'property' => $property->only('id', 'name', 'timezone', 'currency'),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'unit_types' => $property->unitTypes->map(fn ($t) => $t->only('id', 'name', 'capacity', 'base_rate'))->values(),
            'units' => $property->units->map(fn ($u) => $u->only('id', 'name', 'unit_type_id', 'housekeeping_status'))->values(),
            'reservations' => $reservations,
        ];
    }
}
