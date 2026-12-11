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

        // Channex: de verdad si hay clave; si no, simulado (desarrollo y demos).
        $this->app->bind(\App\Modules\Channels\Channex\ChannexApi::class, fn () => config('services.channex.api_key')
            ? new \App\Modules\Channels\Channex\ChannexClient(config('services.channex.api_key'), config('services.channex.base_url'))
            : new \App\Modules\Channels\Channex\SimulatedChannex);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Cambios de reservas, unidades y tarifas que hay que enviar a Channex.
        \App\Modules\Channels\ChannelHooks::register();

        // Registro de actividad: quién cambió qué (reservas, cobros, facturas, equipo…).
        \App\Modules\Activity\Activity::register();

        // Confirmación automática al huésped (email y WhatsApp), una vez guardada la reserva.
        \App\Modules\Reservations\Models\Reservation::created(fn (\App\Modules\Reservations\Models\Reservation $r) => \Illuminate\Support\Facades\DB::afterCommit(function () use ($r) {
            app(\App\Modules\GuestEmails\GuestEmails::class)->onCreated($r);
            try {
                app(\App\Modules\WhatsApp\WhatsApp::class)->onCreated($r);
            } catch (\Throwable $e) {
                report($e); // un fallo de WhatsApp no impide la reserva
            }
            app(\App\Modules\Mail\MailAlerts::class)->newReservation($r);
            self::syncSes($r);
        }));
        // Aviso al equipo cuando se cancela una reserva (en recepción o desde un canal).
        \App\Modules\Reservations\Models\Reservation::updated(function (\App\Modules\Reservations\Models\Reservation $r) {
            if ($r->wasChanged('status') && $r->status === \App\Modules\Reservations\Models\Reservation::CANCELLED) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => app(\App\Modules\Mail\MailAlerts::class)->cancellation($r));
            }
            // Club de fidelización: al terminar una estancia el cliente puede subir de nivel.
            if ($r->wasChanged('status') && $r->status === \App\Modules\Reservations\Models\Reservation::CHECKED_OUT && $r->customer_id) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => app(\App\Modules\Loyalty\Loyalty::class)->recalc([$r->customer_id]));
            }
        });
        // SES.Hospedajes: si cambian las fechas, las personas o el titular, o se cancela,
        // se anula lo comunicado y, si sigue en pie, se comunica de nuevo.
        \App\Modules\Reservations\Models\Reservation::updated(function (\App\Modules\Reservations\Models\Reservation $r) {
            if ($r->wasChanged(['status', 'arrival', 'departure', 'adults', 'children', 'holder_name', 'holder_phone', 'holder_email', 'property_id', 'code'])) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => self::syncSes($r));
            }
        });
        // Lector del buzón de cada alojamiento (IMAP).
        $this->app->bindIf(\App\Modules\Mail\Inbox\InboxReader::class, \App\Modules\Mail\Inbox\ImapInboxReader::class);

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

    /** Comunicación de la reserva a SES.Hospedajes: un fallo no impide guardar la reserva. */
    private static function syncSes(\App\Modules\Reservations\Models\Reservation $r): void
    {
        try {
            app(\App\Modules\Ses\BookingReports::class)->sync($r->fresh() ?? $r);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
