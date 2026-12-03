<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\MoveReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReservationController extends Controller
{
    public function show(Reservation $reservation): JsonResponse
    {
        return response()->json($reservation->load('unit:id,name', 'guests'));
    }

    public function store(Request $request, CreateReservation $action, PropertyAccess $access): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'holder_name' => ['required', 'string', 'max:120'],
            'holder_email' => ['nullable', 'email'],
            'holder_phone' => ['nullable', 'string', 'max:32'],
            'adults' => ['nullable', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'channel' => ['nullable', 'in:direct,booking,airbnb,expedia,other'],
            'locale' => ['nullable', 'in:es,en'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $access->assert($request->user(), Unit::whereKey($data['unit_id'])->value('property_id'));

        return response()->json($action->handle($data), 201);
    }

    public function move(Request $request, Reservation $reservation, MoveReservation $action): JsonResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
        ]);

        return response()->json($action->handle($reservation, $data['unit_id'], $data['arrival'], $data['departure']));
    }
}
