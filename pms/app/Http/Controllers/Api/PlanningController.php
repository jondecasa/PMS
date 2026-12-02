<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\PlanningQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Datos del planning: de un alojamiento o de todos los que el usuario puede ver. */
class PlanningController extends Controller
{
    public function __invoke(Request $request, PlanningQuery $planning, PropertyAccess $access): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:62'],
        ]);

        if (isset($data['property_id'])) {
            $access->assert($request->user(), $data['property_id']);
        }
        $ids = isset($data['property_id']) ? [$data['property_id']] : $access->allowedIds($request->user());

        return response()->json($planning->get($ids, $data['from'] ?? null, (int) ($data['days'] ?? 21)));
    }
}
