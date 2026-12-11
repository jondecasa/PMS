<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Roles;
use App\Modules\Activity\Activity;
use App\Modules\Demo\DemoScenario;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cuentas de demostración: botón «Regenerar demo» (solo el propietario) y
 * cambio de usuario con un desplegable (cualquiera del equipo), para ver qué
 * hace cada perfil sin cerrar sesión. Fuera de las cuentas demo, 404.
 */
class DemoController extends Controller
{
    public function regenerate(DemoScenario $demo, TenantContext $context): RedirectResponse
    {
        $tenant = $context->require();
        abort_unless(DemoScenario::allowed($tenant), 404);

        $n = $demo->regenerate($tenant);

        return redirect('/today')->with('success', __('Demo regenerada con las fechas de hoy: :n reservas nuevas.', ['n' => $n]));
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
