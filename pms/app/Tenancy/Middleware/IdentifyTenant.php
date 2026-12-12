<?php

namespace App\Tenancy\Middleware;

use App\Directory\Services\CellRouter;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifica al cliente de la petición (subdominio o cabecera X-Tenant),
 * comprueba que vive en ESTA celda y lo activa hasta el final de la petición.
 */
class IdentifyTenant
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $this->slugFrom($request);
        if (! $slug) {
            return $this->isBrowser($request)
                ? redirect()->away($this->centralUrl($request))
                : response()->json(['message' => 'Cliente no identificado.'], 400);
        }

        $tenant = Tenant::where('slug', $slug)->first();

        if (! $tenant) {
            return $this->isBrowser($request)
                ? redirect()->away($this->centralUrl($request))
                : $this->notInThisCell($slug);
        }
        if ($tenant->status === 'moving') {
            // Traslado a otra celda: unos minutos sin servicio, y se reintenta.
            return $this->isBrowser($request)
                ? response()->view('errors.moving', ['code' => '503'], 503, ['Retry-After' => '300'])
                : response()->json(['message' => 'Cuenta en traslado. Vuelve a intentarlo en unos minutos.'], 503, ['Retry-After' => '300']);
        }
        if (! $tenant->isActive()) {
            return $this->isBrowser($request)
                ? response()->view('errors.suspended', ['code' => '403'], 403)
                : response()->json(['message' => 'Cuenta no activa.'], 403);
        }

        $this->context->set($tenant);

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }

    private function slugFrom(Request $request): ?string
    {
        $central = config('cells.central_domain');
        $host = $request->getHost();
        if ($central && str_ends_with($host, '.'.$central)) {
            $sub = substr($host, 0, -strlen('.'.$central));
            if ($sub !== '' && ! str_contains($sub, '.')) {
                return strtolower($sub);
            }
        }

        if (config('cells.allow_header_resolution')) {
            $header = $request->header(config('cells.tenant_header'));

            return $header ? strtolower(trim($header)) : null;
        }

        return null;
    }

    private function isBrowser(Request $request): bool
    {
        return ! $request->is('api/*') && ! $request->expectsJson();
    }

    private function centralUrl(Request $request): string
    {
        $port = in_array($request->getPort(), [80, 443], true) ? '' : ':'.$request->getPort();

        return $request->getScheme().'://'.config('cells.central_domain').$port.'/sign-in';
    }

    /** El cliente no está aquí: si existe en otra celda se indica cuál (421). */
    private function notInThisCell(string $slug): Response
    {
        if (config('cells.serves_directory')) {
            $route = app(CellRouter::class)->resolve($slug);
            if ($route && $route['cell_id'] !== config('cells.id')) {
                return response()->json([
                    'message' => 'Este cliente se atiende en otra celda.',
                    'cell_url' => $route['base_url'],
                ], 421);
            }
        }

        return response()->json(['message' => 'Cliente no encontrado.'], 404);
    }
}
