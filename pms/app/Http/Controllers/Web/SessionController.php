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
            return back()->withErrors(['email' => 'Email o contraseña incorrectos.'])->onlyInput('email');
        }

        $request->session()->regenerate();

        // A la página de inicio de su rol (limpieza no tiene "Hoy", contabilidad tampoco).
        return redirect(\App\Modules\Access\Roles::home(Auth::user()->role));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
