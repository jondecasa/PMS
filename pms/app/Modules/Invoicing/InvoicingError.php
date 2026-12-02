<?php

namespace App\Modules\Invoicing;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Operación de facturación no permitida. En la interfaz vuelve con el aviso; en la API, 409. */
class InvoicingError extends RuntimeException
{
    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') || ! $request->expectsJson()) {
            return back()->with('error', $this->getMessage());
        }

        return response()->json(['message' => $this->getMessage()], 409);
    }
}
