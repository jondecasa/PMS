<?php

namespace App\Modules\Security;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;

/**
 * Doble factor de un usuario: secreto TOTP (cifrado con la clave de la app),
 * confirmación con un primer código y 8 códigos de recuperación de un solo
 * uso (se guardan con su SHA-256; el usuario los ve una sola vez).
 */
class TwoFactor
{
    public const RECOVERY_CODES = 8;

    /** Empieza la activación: secreto nuevo, aún sin confirmar. */
    public function start(User $user): string
    {
        $secret = Totp::secret();
        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        return $secret;
    }

    public function secret(User $user): ?string
    {
        return $user->two_factor_secret ? Crypt::decryptString($user->two_factor_secret) : null;
    }

    public function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && $user->two_factor_secret !== null;
    }

    /** Confirma con un código de la app. Devuelve los códigos de recuperación (o null si el código no vale). */
    public function confirm(User $user, string $code): ?array
    {
        $secret = $this->secret($user);
        $step = $secret ? Totp::verify($secret, $code) : null;
        if ($step === null) {
            return null;
        }
        $codes = $this->newRecoveryCodes($user);
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step])->save();

        return $codes;
    }

    /** Código al entrar: de la app (una sola vez por intervalo) o de recuperación (se gasta). */
    public function check(User $user, string $code): ?string
    {
        $secret = $this->secret($user);
        if (! $secret) {
            return null;
        }
        $step = Totp::verify($secret, $code, $user->two_factor_last_step);
        if ($step !== null) {
            $user->forceFill(['two_factor_last_step' => $step])->save();

            return 'totp';
        }

        $plain = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        $hashes = $user->two_factor_recovery_codes ? json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true) : [];
        foreach ($hashes as $i => $hash) {
            if (strlen($plain) === 10 && hash_equals($hash, hash('sha256', $plain))) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => Crypt::encryptString(json_encode(array_values($hashes)))])->save();

                return 'recovery';
            }
        }

        return null;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return $user->two_factor_recovery_codes ? count(json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true)) : 0;
    }

    /** Códigos nuevos (los anteriores dejan de valer). Formato XXXXX-XXXXX. */
    public function newRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = self::chunk().'-'.self::chunk();
        }
        $hashes = array_map(fn ($c) => hash('sha256', str_replace('-', '', $c)), $codes);
        $user->forceFill(['two_factor_recovery_codes' => Crypt::encryptString(json_encode($hashes))])->save();

        return $codes;
    }

    /** Sin caracteres que se confunden al copiarlos a mano (0/O, 1/I/L). */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private static function chunk(): string
    {
        $out = '';
        for ($i = 0; $i < 5; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null, 'two_factor_last_step' => null,
        ])->save();
    }

    /**
     * Huella para «confiar en este equipo» (cookie de 30 días): cambia si se
     * desactiva o se vuelve a activar el doble factor, y entonces deja de valer.
     */
    public function deviceToken(User $user): string
    {
        return hash_hmac('sha256', $user->id.'|'.$user->two_factor_confirmed_at?->getTimestamp().'|'.$user->two_factor_secret, config('app.key'));
    }
}
