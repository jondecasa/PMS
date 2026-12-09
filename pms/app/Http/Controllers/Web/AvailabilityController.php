<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Unidades libres en unas fechas, para el alta de reservas: las que no están
 * en mantenimiento ni tienen una reserva activa que se solape con
 * [arrival, departure), en los alojamientos de la persona.
 */
class AvailabilityController extends Controller
{
    public function __invoke(Request $request, PropertyAccess $access): JsonResponse
    {
        $data = $request->validate([
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
        ]);
        $properties = $access->allowedIds($request->user());
        $busy = Reservation::whereIn('property_id', $properties)->whereIn('status', Reservation::OCCUPYING)
            ->where('arrival', '<', $data['departure'])->where('departure', '>', $data['arrival'])
            ->distinct()->pluck('unit_id');

        return response()->json([
            'free' => Unit::whereIn('property_id', $properties)->where('maintenance', false)
                ->whereNotIn('id', $busy)->orderBy('sort')->pluck('id')->values(),
        ]);
    }
}
