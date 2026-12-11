<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Roles;
use App\Modules\Activity\Activity;
use App\Modules\Demo\DemoScenario;
use App\Modules\Demo\DemoSpaces;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Cuentas de demostración: botones de Configuración → Demo (solo el propietario) y
 * cambio de usuario con un desplegable (cualquiera del equipo), para ver qué
 * hace cada perfil sin cerrar sesión. Fuera de las cuentas demo, 404.
 */
class DemoController extends Controller
{
    /**
     * Botones «Demo apartamentos» y «Demo hotel» (Configuración → Demo): rehace
     * ese espacio demo con las fechas de hoy (lo crea si aún no existe). Si es
     * otro espacio, lleva a su pantalla de acceso, con sus propios usuarios.
     */
    public function regenerate(Request $request, string $space, DemoScenario $demo, DemoSpaces $spaces, TenantContext $context): RedirectResponse|SymfonyResponse
    {
        $current = $context->require();
        abort_unless(DemoScenario::allowed($current), 404);
        $slug = config('demo.spaces')[$space] ?? abort(404);

        $target = $slug === $current->slug ? $current : Tenant::where('slug', $slug)->first();
        if ($target) {
            abort_unless(DemoScenario::allowed($target), 404);
            $n = $demo->regenerate($target);
        } else {
            // Aún no existe: se crea con su estructura, su equipo y reservas de hoy.
            abort_unless(isset(DemoSpaces::spaces()[$slug]) && in_array($slug, config('demo.tenants'), true), 404);
            $target = $spaces->ensure($slug);
            $n = $context->run($target, fn () => Reservation::count());
        }

        if ($target->is($current)) {
            return redirect('/today')->with('success', __('Demo regenerada con las fechas de hoy: :n reservas nuevas.', ['n' => $n]));
        }

        return Inertia::location(CentralLoginController::tenantUrl($request, $slug).'/login');
    }

    public function switchUser(Request $request, TenantContext $context, Activity $activity): RedirectResponse
    {
        abort_unless(DemoScenario::allowed($context->require()), 404);
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        // Del mismo cliente (el modelo va filtrado por el cliente activo).
        $user = User::find($data['user_id']) ?? abort(404);
        $from = $request->user();
        if ($user->is($from)) {
            return back();
        }

        Auth::login($user);
        $request->session()->regenerate();
        $activity->auth('demo_switch', $from, ['to' => $user->name], $user);
        if ($user->locale) {
            $request->session()->put('locale', $user->locale);
        }

        return redirect(Roles::home($user->role))->with('success', __('Ahora eres :name (:role).', ['name' => $user->name, 'role' => __(Roles::ROLES[$user->role]['label'] ?? $user->role)]));
    }
}
