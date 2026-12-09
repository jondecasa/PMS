<?php

namespace App\Http\Middleware;

use App\Modules\Properties\PropertyAccess;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $tenant = app(TenantContext::class)->current();

        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            'tenant' => $tenant?->only('name', 'slug'),
            'auth' => [
                'user' => $request->user()?->only('id', 'name', 'email', 'role'),
                'is_admin' => (bool) $request->user()?->isAdmin(),
                'is_platform' => (bool) $request->user()?->can('platform'),
                'permissions' => $request->user()?->permissions() ?? [],
            ],
            // Alojamientos que ve el usuario y el seleccionado (null = todos).
            // Nombre propio: las páginas usan "properties" para lo que muestran.
            'user_properties' => fn () => $request->user() && $tenant
                ? app(PropertyAccess::class)->allowed($request->user())->map(fn ($p) => $p->only('id', 'name', 'type'))->values()
                : [],
            // Aviso de impago de la suscripción, solo para quien puede resolverlo (propietario).
            'billing_alert' => fn () => $tenant && $request->user()?->isAdmin()
                && \App\Directory\Models\DirectoryTenant::whereKey($tenant->id)->value('billing_status') === 'past_due',
            // Cuenta de demostración regenerable (botón «Regenerar demo» para el propietario).
            'demo' => fn () => $request->user()?->isAdmin() && \App\Modules\Demo\DemoScenario::allowed($tenant),
            // Cuenta de demostración (para todos, también el check-in del huésped): documentos de ejemplo.
            'demo_account' => fn () => \App\Modules\Demo\DemoScenario::allowed($tenant),
            // Mensajes de huéspedes sin leer (para el menú).
            'messages_unread' => fn () => $tenant && $request->user()?->can('frontdesk.view')
                ? app(\App\Modules\Messaging\Messaging::class)->unread(app(PropertyAccess::class)->scopeIds($request)) : 0,
            'selected_property' => fn () => $request->user() && $tenant ? app(PropertyAccess::class)->selected($request) : null,
            'flash' => [
                // Identificador único por aviso: Inertia conserva la referencia de props iguales,
                // y dos avisos con el mismo texto seguidos no volverían a mostrarse.
                'id' => fn () => $request->session()->has('success') || $request->session()->has('error') ? (string) Str::ulid() : null,
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'undo' => fn () => $request->session()->get('undo'),
                'opened' => fn () => $request->session()->get('opened'),
                'checked_in' => fn () => $request->session()->get('checked_in'),
                'checkin_link' => fn () => $request->session()->get('checkin_link'),
                'invoice' => fn () => $request->session()->get('invoice'),
                'payment_link' => fn () => $request->session()->get('payment_link'),
                'channel_iframe' => fn () => $request->session()->get('channel_iframe'),
                'credentials' => fn () => $request->session()->get('credentials'),
                'demo_sent' => fn () => $request->session()->get('demo_sent'),
            ],
        ];
    }
}
