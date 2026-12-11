<?php

namespace App\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Páginas de error dentro de la aplicación.
 *
 * - Navegación de Inertia (clic en un enlace, envío de un formulario): la página
 *   «Error» de la propia aplicación, en lugar de la ventana con el HTML del error.
 * - Página completa de alguien con la sesión abierta en su cuenta: la misma página,
 *   con el menú lateral, para que pueda seguir trabajando.
 * - El resto (enlaces rotos sin sesión, mantenimiento, peticiones JSON): las
 *   páginas de resources/views/errors, que no dependen de JavaScript.
 */
final class ErrorPages
{
    /** Errores que se pintan dentro de la aplicación. */
    private const STATUSES = [403, 404, 405, 410, 413, 429, 500];

    public static function respond(Response $response, Throwable $e, Request $request): Response
    {
        $status = $response->getStatusCode();
        $inertia = $request->hasHeader('X-Inertia');

        // Formulario enviado con la sesión caducada: se vuelve atrás con un aviso.
        if ($status === 419 && $inertia) {
            return back()->with('error', __('La sesión ha caducado por inactividad. Vuelve a intentarlo.'));
        }

        if (! in_array($status, self::STATUSES, true)) {
            return $response;
        }
        // Los errores internos, en desarrollo, con todo el detalle.
        if ($status >= 500 && config('app.debug')) {
            return $response;
        }
        if (! $inertia && ($request->expectsJson() || ! $request->isMethod('GET') || ! self::signedIn($request))) {
            return $response;
        }

        try {
            // Si el error saltó antes del middleware de Inertia (p. ej. al buscar el
            // registro de la URL), faltan los datos del menú: se añaden aquí.
            $shared = Inertia::getShared('auth') === null && self::signedIn($request)
                ? app(HandleInertiaRequests::class)->share($request)
                : [];

            return Inertia::render('Error', [...$shared, 'status' => $status])
                ->toResponse($request)
                ->setStatusCode($status);
        } catch (Throwable) {
            // Si la propia página falla (base de datos caída…), queda la estática.
            return $response;
        }
    }

    private static function signedIn(Request $request): bool
    {
        try {
            return $request->hasSession() && $request->user() !== null
                && app(TenantContext::class)->current() !== null;
        } catch (Throwable) {
            return false;
        }
    }
}
