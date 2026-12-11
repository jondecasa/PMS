<?php

use App\Http\Controllers\Web\TlsCheckController;
use App\Http\Middleware\EnsurePropertyAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HideServerDetails;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SetLocale;
use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\Exceptions\TenantContextMissing;
use App\Tenancy\Middleware\EnsureUserBelongsToTenant;
use App\Tenancy\Middleware\IdentifyTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Certificados HTTPS bajo demanda (Docker): ¿es un dominio nuestro? Sin sesión ni cookies.
            Route::get('_tls/allowed', TlsCheckController::class);

            // API interna entre directorio y celdas (alta de clientes).
            Route::prefix('internal')->middleware('api')->group(base_path('routes/internal.php'));

            // Directorio global: solo si esta instalación lo sirve.
            if (config('cells.serves_directory')) {
                Route::prefix('directory')->middleware('api')->group(base_path('routes/directory.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(HideServerDetails::class);
        // Detrás de otro proxy (Docker con TLS_MODE=proxy): sus IPs, o * si solo él llega a la app.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
        $middleware->web(append: [SetLocale::class, HandleInertiaRequests::class]);
        // Notificación de Redsys: la envía su servidor (sin sesión ni token CSRF); la protege su firma.
        // (pago/*/notificacion: la ruta antigua, para los pagos que se iniciaron con ella).
        $middleware->validateCsrfTokens(except: ['pay/*/notification', 'pago/*/notificacion']);
        // Rutas antiguas en español: redirección permanente a la nueva en inglés.
        $middleware->prepend(\App\Http\Middleware\RedirectLegacyPaths::class);
        $middleware->alias([
            'tenant' => IdentifyTenant::class,
            'tenant.user' => EnsureUserBelongsToTenant::class,
            'property.access' => EnsurePropertyAccess::class,
            'two.factor' => RequireTwoFactor::class,
        ]);
        // El cliente se identifica antes de autenticar: así el usuario y su
        // token se buscan ya filtrados por cliente.
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            IdentifyTenant::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Nunca revelar detalles de un intento de acceso cruzado al cliente.
        $exceptions->render(function (CrossTenantAccess|TenantContextMissing $e) {
            report($e);

            return response()->json(['message' => 'Operación no permitida.'], 403);
        });
        $exceptions->dontFlash(['document_number']);
        // Páginas de error de la propia aplicación (ver App\Http\ErrorPages).
        $exceptions->respond(fn (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) => \App\Http\ErrorPages::respond($response, $e, $request));
    })->create();
