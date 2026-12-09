<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Certificados HTTPS bajo demanda (Docker, deploy/docker/Caddyfile): antes de
 * pedir a Let's Encrypt el certificado de un subdominio, Caddy pregunta aquí si
 * es el dominio central o el de un cliente que existe. Así nadie puede hacer
 * pedir certificados para dominios inventados. Solo responde desde la propia
 * máquina; a cualquier otro, 404.
 */
class TlsCheckController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);

        return response('', $this->allowed(strtolower(trim((string) $request->query('domain')))) ? 200 : 404);
    }

    private function allowed(string $domain): bool
    {
        $central = strtolower((string) config('cells.central_domain'));
        if ($domain === '' || $central === '') {
            return false;
        }
        if ($domain === $central) {
            return true;
        }
        if (! str_ends_with($domain, '.'.$central)) {
            return false;
        }
        $slug = substr($domain, 0, -strlen('.'.$central));

        return ! str_contains($slug, '.') && Tenant::where('slug', $slug)->exists();
    }
}
