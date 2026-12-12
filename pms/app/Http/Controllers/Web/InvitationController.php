<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Access\Invitations;
use App\Modules\Access\Roles;
use App\Modules\Activity\Activity;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** Aceptar la invitación al equipo: elegir la contraseña y entrar. */
class InvitationController extends Controller
{
    public function __construct(private Invitations $invitations, private Activity $activity) {}

    public function show(TenantContext $context, string $token): Response
    {
        $user = $this->invitations->find($token);

        return Inertia::render('Auth/Invitation', [
            'tenant' => $context->require()->only('name', 'slug'),
            'invitee' => $user?->only('name', 'email'),
            'token' => $token,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $user = $this->invitations->find($token);
        if (! $user) {
            return back()->with('error', __('El enlace ya no vale: ha caducado o ya se ha usado. Pide que te reenvíen la invitación.'));
        }
        $data = $request->validate([
            'password' => ['required', 'string', 'min:10', 'max:100', 'confirmed'],
        ], ['password.confirmed' => __('Las dos contraseñas no coinciden.')]);

        $this->invitations->accept($user, $data['password']);
        Auth::login($user);
        $request->session()->regenerate();
        $this->activity->auth('invitation_accepted', $user);
        $request->session()->put('locale', $user->locale ?? app()->getLocale());

        if ($user->two_factor_required) {
            return redirect()->route('profile')->with('error', __('Tu administrador pide el doble factor: actívalo para seguir.'));
        }

        return redirect(Roles::home($user->role))->with('success', __('Hola, :name. Ya estás dentro: la próxima vez entra con tu email y tu contraseña.', ['name' => explode(' ', $user->name)[0]]));
    }
}
