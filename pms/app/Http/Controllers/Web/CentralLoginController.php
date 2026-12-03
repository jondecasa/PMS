<?php

namespace App\Http\Controllers\Web;

use App\Directory\Services\CellRouter;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Entrada común (dominio central): el usuario escribe el identificador de su
 * alojamiento y se le envía a su subdominio, que el enrutador lleva a su celda.
 */
class CentralLoginController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Central/Login', ['domain' => config('cells.central_domain'), 'demo' => app()->isLocal()]);
    }

    public function go(Request $request, CellRouter $router): HttpResponse
    {
        $slug = strtolower(trim($request->validate(['slug' => ['required', 'string', 'max:63']])['slug']));
        $route = $router->resolve($slug);

        if (! $route || $route['status'] !== 'active') {
            return back()->withErrors(['slug' => __('No encontramos ningún alojamiento con ese identificador.')]);
        }

        return Inertia::location(self::tenantUrl($request, $slug).'/login');
    }

    public static function tenantUrl(Request $request, string $slug): string
    {
        $port = in_array($request->getPort(), [80, 443], true) ? '' : ':'.$request->getPort();

        return $request->getScheme().'://'.$slug.'.'.config('cells.central_domain').$port;
    }
}
