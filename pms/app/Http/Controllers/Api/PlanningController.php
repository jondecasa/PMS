<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Reservations\PlanningQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Datos del planning: unidades agrupadas por tipología y reservas del rango. */
class PlanningController extends Controller
{
    public function __invoke(Request $request, PlanningQuery $planning): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:62'],
        ]);

        return response()->json($planning->get($data['property_id'] ?? null, $data['from'] ?? null, (int) ($data['days'] ?? 21)));
    }
}
