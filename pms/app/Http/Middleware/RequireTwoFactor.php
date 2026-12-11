<?php

namespace App\Http\Middleware;

use App\Modules\Security\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Si el administrador le exige el doble factor a un usuario y aún no lo tiene,
 * solo puede ir a su perfil (para activarlo), cambiar el idioma o salir.
 */
class RequireTwoFactor
{
    private const ALLOWED = ['profile', 'profile/*', 'logout', 'language'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->two_factor_required && ! app(TwoFactor::class)->enabled($user) && ! $request->is(...self::ALLOWED)) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => __('Tu administrador pide el doble factor: actívalo para seguir.')], 403);
            }

            return redirect()->route('profile')->with('error', __('Tu administrador pide el doble factor: actívalo para seguir.'));
        }

        return $next($request);
    }
}
