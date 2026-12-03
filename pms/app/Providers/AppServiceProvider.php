<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Una instancia por petición o trabajo: la caché de permisos no pasa de uno a otro.
        $this->app->scoped(\App\Modules\Properties\PropertyAccess::class);

        // Pasarela de cobro: Stripe si hay clave; si no, simulada (desarrollo).
        $this->app->bind(\App\Modules\Billing\Payments\PaymentGateway::class, fn () => config('services.stripe.secret')
            ? new \App\Modules\Billing\Payments\StripeGateway(new \Stripe\StripeClient(config('services.stripe.secret')))
            : new \App\Modules\Billing\Payments\SimulatedGateway);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Páginas de error: una ruta que no existe no pasa por SetLocale, así que
        // el idioma sale del navegador. Se fija antes de pintar los textos.
        \Illuminate\Support\Facades\View::composer(['errors::*', 'errors.*'], function () {
            $request = request();
            app()->setLocale($request->attributes->get('locale')
                ?? \App\Support\Locale::valid($request->hasSession() ? $request->session()->get('locale') : null)
                ?? $request->getPreferredLanguage(\App\Support\Locale::SUPPORTED)
                ?? config('app.locale'));
        });

        // Gestiona sociedades, alojamientos y equipo: propietario con acceso a todos.
        \Illuminate\Support\Facades\Gate::define('admin', fn (\App\Models\User $user) => $user->isAdmin());

        // Sección Plataforma: administradores de la cuenta de Kaku que factura la suscripción,
        // en la celda que sirve el directorio (de ahí salen clientes, cobros y tarifas).
        \Illuminate\Support\Facades\Gate::define('platform', fn (\App\Models\User $user) => $user->isAdmin()
            && config('cells.serves_directory')
            && app(\App\Tenancy\TenantContext::class)->current()?->slug === config('billing.issuer.tenant'));

        // Un Gate por permiso de rol: "can:reservations.manage" en rutas y $user->can() en código.
        foreach (array_keys(\App\Modules\Access\Roles::PERMISSIONS) as $permission) {
            \Illuminate\Support\Facades\Gate::define($permission, fn (\App\Models\User $user) => $user->hasPermission($permission));
        }
    }
}
