<?php

namespace App\Modules\Reservations\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Operación de recepción no permitida (unidad ocupada, estado incorrecto...). */
class UnitNotAvailable extends RuntimeException
{
    public function render(Request $request): Response
    {
        // Interfaz (Inertia): vuelve a la página con el aviso. API: 409 en JSON.
        if ($request->header('X-Inertia') || ! $request->expectsJson()) {
            return back()->with('error', $this->getMessage());
        }

        return response()->json(['message' => $this->getMessage()], 409);
    }
}
