<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** API interna: el directorio pide a esta celda que cree el espacio de un cliente o cambie su estado. */
class TenantController extends Controller
{
    public function store(Request $request, TenantRegistry $registry): JsonResponse
    {
        if (! $this->authorized($request)) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'slug' => ['required', 'string', 'max:63'],
            'name' => ['required', 'string', 'max:160'],
        ]);

        // Idempotente: el directorio puede reintentar.
        if (Tenant::whereKey($data['id'])->exists()) {
            return response()->json(['message' => 'Ya existe.']);
        }

        $registry->createLocal($data['id'], $data['slug'], $data['name']);

        return response()->json(['message' => 'Creado.', 'cell' => config('cells.id')], 201);
    }

    /** El directorio pregunta si un cliente está en esta celda y en qué estado (traslados). */
    public function show(Request $request, string $id): JsonResponse
    {
        if (! $this->authorized($request)) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }
        $tenant = Tenant::whereKey($id)->first();

        return $tenant ? response()->json($tenant->only('id', 'slug', 'status')) : response()->json(['message' => 'No está en esta celda.'], 404);
    }

    /** El directorio activa o suspende a un cliente de esta celda (o lo activa al terminar un traslado). */
    public function status(Request $request, string $id): JsonResponse
    {
        if (! $this->authorized($request)) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }
        $data = $request->validate(['status' => ['required', 'in:active,suspended,moving']]);
        Tenant::whereKey($id)->firstOrFail()->forceFill(['status' => $data['status']])->save();

        return response()->json(['message' => 'Actualizado.']);
    }

    private function authorized(Request $request): bool
    {
        $expected = (string) config('services.cells.internal_token');

        return $expected !== '' && hash_equals($expected, (string) $request->bearerToken());
    }
}
