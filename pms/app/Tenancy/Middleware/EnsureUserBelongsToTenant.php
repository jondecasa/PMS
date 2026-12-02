<?php

namespace App\Tenancy\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Defensa extra: el usuario autenticado debe ser del cliente activo. */
class EnsureUserBelongsToTenant
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->tenant_id !== $this->context->id()) {
            return response()->json(['message' => 'No autorizado para este cliente.'], 403);
        }

        return $next($request);
    }
}
