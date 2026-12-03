<?php

namespace App\Modules\Housekeeping;

use App\Models\User;
use App\Modules\Housekeeping\Models\HousekeepingLog;
use App\Modules\Properties\Models\Unit;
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
}
