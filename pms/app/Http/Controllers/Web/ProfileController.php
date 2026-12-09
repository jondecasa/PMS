<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Access\Roles;
use App\Modules\Activity\Activity;
use App\Modules\Security\Totp;
use App\Modules\Security\TwoFactor;
use App\Tenancy\TenantContext;
use App\Support\Locale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Perfil del usuario que ha iniciado sesión: su nombre, su idioma, su
 * contraseña y el doble factor. El email y el rol los gestiona el
 * administrador en «Equipo».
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
            'two_factor' => $this->twoFactorState($request),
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

    /** Doble factor: estado y, mientras se activa, el QR y la clave para la app. */
    private function twoFactorState(Request $request): array
    {
        $u = $request->user();
        $tf = app(TwoFactor::class);
        $enabled = $tf->enabled($u);
        $secret = ! $enabled ? $tf->secret($u) : null;

        return [
            'enabled' => $enabled,
            'required' => (bool) $u->two_factor_required,
            'confirmed_at' => $u->two_factor_confirmed_at?->toIso8601String(),
            'recovery_left' => $enabled ? $tf->remainingRecoveryCodes($u) : 0,
            'setup' => $secret ? [
                'secret' => trim(chunk_split($secret, 4, ' ')),
                'qr' => Totp::qr(Totp::uri($secret, config('app.name').' · '.app(TenantContext::class)->require()->name, $u->email)),
            ] : null,
            // Solo justo después de generarlos: no se vuelven a enseñar.
            'recovery_codes' => $request->session()->get('recovery_codes'),
        ];
    }

    public function twoFactorStart(Request $request): RedirectResponse
    {
        $this->confirmPassword($request);
        app(TwoFactor::class)->start($request->user());

        return back()->with('success', __('Escanea el código con tu app y escribe el código de 6 cifras.'));
    }

    public function twoFactorConfirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $codes = app(TwoFactor::class)->confirm($request->user(), $data['code']);
        if (! $codes) {
            return back()->withErrors(['code' => __('El código no es correcto. Comprueba que la hora del móvil es la correcta.')]);
        }
        app(Activity::class)->auth('two_factor_enabled', $request->user());

        return back()->with('success', __('Doble factor activado.'))->with('recovery_codes', $codes);
    }

    public function twoFactorCodes(Request $request): RedirectResponse
    {
        $this->confirmPassword($request);
        abort_unless(app(TwoFactor::class)->enabled($request->user()), 422);
        $codes = app(TwoFactor::class)->newRecoveryCodes($request->user());
        app(Activity::class)->auth('recovery_codes_regenerated', $request->user());

        return back()->with('success', __('Códigos de recuperación nuevos. Los anteriores ya no valen.'))->with('recovery_codes', $codes);
    }

    public function twoFactorDisable(Request $request): RedirectResponse
    {
        $user = $request->user();
        $tf = app(TwoFactor::class);
        if ($tf->enabled($user)) {
            if ($user->two_factor_required) {
                return back()->with('error', __('Tu administrador pide el doble factor: no puedes desactivarlo.'));
            }
            $this->confirmPassword($request);
            app(Activity::class)->auth('two_factor_disabled', $user);
        }
        $tf->disable($user);

        return back()->with('success', __('Doble factor desactivado.'));
    }

    private function confirmPassword(Request $request): void
    {
        $request->validate(['current_password' => ['required', 'current_password']], [
            'current_password.current_password' => __('La contraseña actual no es correcta.'),
        ]);
    }
}
