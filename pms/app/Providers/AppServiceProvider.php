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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Gestiona sociedades, alojamientos y equipo: propietario con acceso a todos.
        \Illuminate\Support\Facades\Gate::define('admin', fn (\App\Models\User $user) => $user->isAdmin());
    }
}
