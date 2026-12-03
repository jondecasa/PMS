<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Access\Roles;
use App\Support\Locale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Perfil del usuario que ha iniciado sesión: su nombre, su idioma y su
 * contraseña. El email y el rol los gestiona el administrador en «Equipo».
 */
class ProfileController extends Controller
{
    public function show(Request $request): Response
    {
        $u = $request->user();

        return Inertia::render('Profile', [
            'profile' => [
                ...$u->only('name', 'email'),
                'role' => __(Roles::ROLES[$u->role]['label'] ?? $u->role),
                'locale' => $u->locale ?? app()->getLocale(),
            ],
            'locales' => Locale::NAMES,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'locale' => ['required', Rule::in(Locale::SUPPORTED)],
        ]);
        $request->user()->forceFill($data)->save();
        $request->session()->put('locale', $data['locale']);
        app()->setLocale($data['locale']); // el aviso ya sale en el idioma elegido

        return back()->with('success', __('Perfil guardado.'));
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:10', 'max:100', 'confirmed', 'different:current_password'],
        ], [
            'current_password.current_password' => __('La contraseña actual no es correcta.'),
            'password.different' => __('La nueva contraseña tiene que ser distinta de la actual.'),
        ]);
        $request->user()->forceFill(['password' => $data['password']])->save();

        return back()->with('success', __('Contraseña cambiada.'));
    }
}
