<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Activity\Activity;
use App\Modules\Security\TwoFactor;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Inicio de sesión dentro del subdominio de un cliente. Solo encuentra usuarios
 * de ese cliente. Con el doble factor activado, tras la contraseña se pide el
 * código de la app (o uno de recuperación), salvo en un equipo de confianza.
 */
class SessionController extends Controller
{
    /** Minutos para escribir el código tras la contraseña. */
    private const CHALLENGE_MINUTES = 10;

    /** Intentos de código antes de volver a pedir la contraseña. */
    private const CHALLENGE_ATTEMPTS = 5;

    /** Días que se confía en un equipo marcado. */
    public const TRUST_DAYS = 30;

    public function __construct(private TwoFactor $twoFactor, private Activity $activity) {}

    public function create(TenantContext $context): Response
    {
        return Inertia::render('Auth/Login', ['tenant' => $context->require()->only('name', 'slug'), 'demo' => app()->isLocal()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = Auth::getProvider()->retrieveByCredentials(['email' => $credentials['email']]);
        if (! $user || ! Auth::getProvider()->validateCredentials($user, $credentials)) {
            $this->activity->auth('login_failed', null, ['email' => mb_substr($credentials['email'], 0, 160)], $user);

            return back()->withErrors(['email' => __('Email o contraseña incorrectos.')])->onlyInput('email');
        }

        if ($this->twoFactor->enabled($user) && ! $this->trusted($request, $user)) {
            $request->session()->put('login.two_factor', ['id' => $user->id, 'remember' => $request->boolean('remember'), 'at' => now()->getTimestamp(), 'tries' => 0]);

            return redirect()->route('login.two-factor');
        }

        return $this->complete($request, $user, $request->boolean('remember'), $this->twoFactor->enabled($user) ? 'trusted_device' : 'password');
    }

    /** Segundo paso: el código de la app. */
    public function challenge(Request $request, TenantContext $context): Response|RedirectResponse
    {
        if (! $this->pending($request)) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/TwoFactor', ['tenant' => $context->require()->only('name', 'slug'), 'trust_days' => self::TRUST_DAYS]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20'], 'trust' => ['boolean']]);
        $pending = $this->pending($request);
        $user = $pending ? User::find($pending['id']) : null;
        if (! $user || ! $this->twoFactor->enabled($user)) {
            $request->session()->forget('login.two_factor');

            return redirect()->route('login')->withErrors(['email' => __('Vuelve a escribir tu contraseña.')]);
        }

        $method = $this->twoFactor->check($user, $data['code']);
        if (! $method) {
            $this->activity->auth('two_factor_failed', null, [], $user);
            $pending['tries']++;
            if ($pending['tries'] >= self::CHALLENGE_ATTEMPTS) {
                $request->session()->forget('login.two_factor');

                return redirect()->route('login')->withErrors(['email' => __('Demasiados códigos incorrectos. Vuelve a entrar.')]);
            }
            $request->session()->put('login.two_factor', $pending);

            return back()->withErrors(['code' => __('El código no es correcto.')]);
        }

        $request->session()->forget('login.two_factor');
        if ($request->boolean('trust')) {
            Cookie::queue(Cookie::make($this->trustCookie($user), $this->twoFactor->deviceToken($user), self::TRUST_DAYS * 24 * 60, null, null, null, true, false, 'lax'));
        }
        if ($method === 'recovery') {
            $this->activity->auth('recovery_code_used', $user, ['left' => $this->twoFactor->remainingRecoveryCodes($user)]);
        }

        return $this->complete($request, $user, $pending['remember'], $method === 'recovery' ? 'recovery_code' : 'two_factor');
    }

    /** Cambia el idioma del usuario (se guarda en su cuenta y en la sesión). */
    public function locale(Request $request): RedirectResponse
    {
        $data = $request->validate(['locale' => ['required', 'in:'.implode(',', \App\Support\Locale::SUPPORTED)]]);
        $request->user()->forceFill(['locale' => $data['locale']])->save();
        $request->session()->put('locale', $data['locale']);

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->activity->auth('logout', $request->user());
        $locale = $request->session()->get('locale');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('locale', $locale); // la pantalla de acceso sigue en su idioma

        return redirect()->route('login');
    }

    private function complete(Request $request, User $user, bool $remember, string $method): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();
        $this->activity->auth('login', $user, ['method' => $method]);

        // Su idioma guardado; si no tiene, se guarda el que está usando.
        $locale = $user->locale ?? app()->getLocale();
        $request->session()->put('locale', $locale);
        if (! $user->locale) {
            $user->forceFill(['locale' => $locale])->save();
        }

        // Si el administrador le exige el doble factor y no lo tiene, primero a activarlo.
        if ($user->two_factor_required && ! $this->twoFactor->enabled($user)) {
            return redirect()->route('profile')->with('error', __('Tu administrador pide el doble factor: actívalo para seguir.'));
        }

        // A la página de inicio de su rol (limpieza no tiene "Hoy", contabilidad tampoco).
        return redirect(\App\Modules\Access\Roles::home($user->role));
    }

    /** @return array{id: int, remember: bool, at: int, tries: int}|null */
    private function pending(Request $request): ?array
    {
        $p = $request->session()->get('login.two_factor');

        return $p && now()->getTimestamp() - $p['at'] <= self::CHALLENGE_MINUTES * 60 ? $p : null;
    }

    private function trusted(Request $request, User $user): bool
    {
        $cookie = $request->cookie($this->trustCookie($user));

        return is_string($cookie) && hash_equals($this->twoFactor->deviceToken($user), $cookie);
    }

    private function trustCookie(User $user): string
    {
        return 'tfa_trust_'.$user->id;
    }
}
