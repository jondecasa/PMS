<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** Inicio de sesión dentro del subdominio de un cliente. Solo encuentra usuarios de ese cliente. */
class SessionController extends Controller
{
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

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => __('Email o contraseña incorrectos.')])->onlyInput('email');
        }

        $request->session()->regenerate();
        // Su idioma guardado; si no tiene, se guarda el que está usando.
        $locale = Auth::user()->locale ?? app()->getLocale();
        $request->session()->put('locale', $locale);
        if (! Auth::user()->locale) {
            Auth::user()->forceFill(['locale' => $locale])->save();
        }

        // A la página de inicio de su rol (limpieza no tiene "Hoy", contabilidad tampoco).
        return redirect(\App\Modules\Access\Roles::home(Auth::user()->role));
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
        $locale = $request->session()->get('locale');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('locale', $locale); // la pantalla de acceso sigue en su idioma

        return redirect()->route('login');
    }
}
