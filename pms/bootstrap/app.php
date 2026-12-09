<?php

use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\Exceptions\TenantContextMissing;
use App\Tenancy\Middleware\EnsureUserBelongsToTenant;
use App\Tenancy\Middleware\IdentifyTenant;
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
            // API interna entre directorio y celdas (alta de clientes).
            Route::prefix('internal')->middleware('api')->group(base_path('routes/internal.php'));

            // Directorio global: solo si esta instalación lo sirve.
            if (config('cells.serves_directory')) {
                Route::prefix('directory')->middleware('api')->group(base_path('routes/directory.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\HideServerDetails::class);
        $middleware->web(append: [\App\Http\Middleware\SetLocale::class, \App\Http\Middleware\HandleInertiaRequests::class]);
        // Notificación de Redsys: la envía su servidor (sin sesión ni token CSRF); la protege su firma.
        $middleware->validateCsrfTokens(except: ['pago/*/notificacion']);
        $middleware->alias([
            'tenant' => IdentifyTenant::class,
            'tenant.user' => EnsureUserBelongsToTenant::class,
            'property.access' => \App\Http\Middleware\EnsurePropertyAccess::class,
            'two.factor' => \App\Http\Middleware\RequireTwoFactor::class,
        ]);
        // El cliente se identifica antes de autenticar: así el usuario y su
        // token se buscan ya filtrados por cliente.
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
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
    })->create();
