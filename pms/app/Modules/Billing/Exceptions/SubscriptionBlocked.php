<?php

namespace App\Modules\Billing\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Reserva nueva o movimiento con la suscripción bloqueada por impago. */
class SubscriptionBlocked extends RuntimeException
{
    public function render(Request $request): Response
    {
        // Interfaz (Inertia): vuelve a la página con el aviso. API: 402 en JSON.
        if ($request->header('X-Inertia') || ! $request->expectsJson()) {
            return back()->with('error', $this->getMessage());
        }

        return response()->json(['message' => $this->getMessage(), 'code' => 'subscription_blocked'], 402);
    }
}
