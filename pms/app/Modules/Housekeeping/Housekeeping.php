<?php

namespace App\Modules\Housekeeping;

use App\Models\User;
use App\Modules\Housekeeping\Models\HousekeepingLog;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/** Cambia el estado de limpieza de una unidad y lo deja apuntado en el registro. */
class Housekeeping
{
    public function set(Unit $unit, string $status, ?User $user, string $source = 'manual'): void
    {
        DB::transaction(function () use ($unit, $status, $user, $source) {
            $from = $unit->housekeeping_status;
            $unit->forceFill(['housekeeping_status' => $status])->save();
            if ($from === $status) { // sin cambio real (doble clic, salida de una unidad ya por limpiar)
                return;
            }
            HousekeepingLog::create([
                'property_id' => $unit->property_id,
                'unit_id' => $unit->id,
                'from_status' => $from,
                'to_status' => $status,
                'source' => $source,
                'user_id' => $user?->id,
                'user_name' => $user?->name,
            ]);
        });
    }

    /**
     * Revisión nocturna: las unidades limpias con un huésped alojado que no
     * sale ese día pasan a «Por revisar» (servicio de habitación ocupada).
     * Las que están «Por limpiar» o ya «Por revisar» no se tocan.
     *
     * @param  string  $date  fecha local del alojamiento (AAAA-MM-DD)
     * @return int unidades que han cambiado
     */
    public function inspectStayovers(Property $property, string $date): int
    {
        $units = Unit::where('property_id', $property->id)
            ->where('housekeeping_status', 'clean')
            ->whereHas('reservations', fn ($q) => $q->where('status', Reservation::CHECKED_IN)
                ->where('arrival', '<', $date)       // ya ha dormido aquí al menos una noche
                ->where('departure', '>', $date))    // y no se va hoy
            ->get();

        foreach ($units as $unit) {
            $this->set($unit, 'inspect', null, 'auto');
        }

        return $units->count();
    }
}
