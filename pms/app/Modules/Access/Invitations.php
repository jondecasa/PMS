<?php

namespace App\Modules\Access;

use App\Models\User;
use App\Modules\Access\Mail\TeamInvitationMail;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Invitaciones al equipo por email.
 *
 *  1. El administrador da de alta a la persona (nombre, email, rol y
 *     alojamientos) sin poner contraseña: se le envía un enlace personal.
 *  2. El usuario existe desde ese momento, pero con una contraseña aleatoria
 *     que nadie conoce: no puede entrar hasta aceptar.
 *  3. Con el enlace elige su contraseña y entra. El enlace sirve una vez y
 *     caduca a los 7 días; el administrador puede reenviarlo (el anterior deja
 *     de valer) o cancelar la invitación (se borra el usuario).
 *
 * Del enlace solo se guarda la huella SHA-256: con la base de datos no se
 * puede reconstruir.
 */
class Invitations
{
    public const DAYS = 7;

    public function __construct(private TenantContext $context) {}

    /** Prepara un usuario nuevo como invitado (antes de guardarlo). */
    public static function prepare(User $user, ?User $by): void
    {
        $user->password = Str::random(64);
        $user->forceFill(['invited_by' => $by?->id]);
    }

    /** Genera un enlace nuevo (anula el anterior) y lo envía por email. */
    public function send(User $user, ?User $by): string
    {
        $token = Str::random(48);
        $user->forceFill(['invitation_hash' => self::hash($token), 'invited_at' => now(), 'invited_by' => $by?->id ?? $user->invited_by])->save();
        $url = url("/invitation/{$token}");

        Mail::to($user->email, $user->name)->send(
            (new TeamInvitationMail($user->name, $this->context->require()->name, $by?->name, $url, self::DAYS))
                ->locale($user->locale ?? app()->getLocale())
        );

        return $url;
    }

    /** Usuario invitado con ese enlace, si aún vale. */
    public function find(string $token): ?User
    {
        $user = User::where('invitation_hash', self::hash($token))->first();

        return $user && $user->invited_at?->gt(now()->subDays(self::DAYS)) ? $user : null;
    }

    /** Acepta la invitación: su contraseña, el email queda verificado y el enlace deja de valer. */
    public function accept(User $user, string $password): void
    {
        $user->password = $password;
        $user->forceFill(['invitation_hash' => null, 'email_verified_at' => now()])->save();
    }

    public static function pending(User $user): bool
    {
        return $user->invitation_hash !== null;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
