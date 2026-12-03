<?php

namespace App\Http\Middleware;

use App\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idioma de la petición: ?lang= (páginas públicas, se recuerda en la sesión),
 * el guardado en la sesión (el del usuario al entrar o al cambiarlo) o, si
 * no hay, el del navegador. Por defecto, español.
 *
 * No consulta el usuario: aquí el cliente aún no está identificado.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->hasSession() ? $request->session() : null;

        if ($lang = Locale::valid($request->query('lang'))) {
            $session?->put('locale', $lang);
        }

        $locale = Locale::valid($session?->get('locale'))
            ?? $request->getPreferredLanguage(Locale::SUPPORTED)
            ?? config('app.locale');

        // Sin cabecera Accept-Language, Symfony devuelve el primero de la lista (es).
        app()->setLocale($locale);
        $request->attributes->set('locale', $locale); // para las páginas de error

        return $next($request);
    }
}
