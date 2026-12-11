<?php

namespace App\Http\Middleware;

use App\Http\RouteNames;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Las rutas pasaron del español al inglés. Los enlaces antiguos (emails ya enviados
 * a huéspedes, avisos, marcadores del equipo) se redirigen para siempre (301) a la
 * ruta nueva, con la misma consulta. Solo GET: los formularios ya usan las nuevas.
 */
class RedirectLegacyPaths
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            $new = RouteNames::translate($request->path());
            if ($new !== null && $new !== '/'.$request->path()) {
                $query = $request->getQueryString();

                return redirect()->to($new.($query ? '?'.$query : ''), 301);
            }
        }

        return $next($request);
    }
}
