<?php

namespace App\Modules\Mail;

use App\Modules\GuestEmails\GuestMessageMail;
use App\Modules\Mail\Models\MailAccount;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\Mailable as BaseMailable;
use Illuminate\Support\Facades\Mail;

/**
 * Envía los emails de un alojamiento: desde su cuenta de correo (su SMTP y su
 * dirección como remitente) si la tiene configurada; si no, desde el correo de
 * la plataforma, con «responder a» del alojamiento.
 */
class PropertyMailer
{
    public function account(?string $propertyId): ?MailAccount
    {
        return $propertyId ? MailAccount::where('property_id', $propertyId)->first() : null;
    }

    /** @param  string|array<int, string>  $to */
    public function send(?string $propertyId, string|array $to, Mailable $mail, ?string $locale = null): void
    {
        $account = $this->account($propertyId);
        if ($account && $mail instanceof BaseMailable) {
            // El remitente es la cuenta del alojamiento (su SMTP no deja enviar como otro).
            $mail->from($account->email, $account->from_name ?: null);
        }
        $pending = ($account ? Mail::mailer($this->register($account)) : Mail::mailer())->to($to);
        if ($locale) {
            $pending->locale($locale);
        }
        $pending->send($mail);
    }

    /** Envía un email de prueba con la cuenta. Devuelve el error, o null si salió. */
    public function test(MailAccount $account, string $to): ?string
    {
        try {
            Mail::mailer($this->register($account))->to($to)->send((new GuestMessageMail(
                __('Prueba de correo de :name', ['name' => $account->from_name ?: $account->email]),
                __('Este es un email de prueba enviado desde Kaku con la cuenta :email.', ['email' => $account->email])."\n\n".__('Si lo recibes, los emails a tus huéspedes saldrán desde esta dirección.'),
                $account->from_name ?: $account->email,
            ))->from($account->email, $account->from_name ?: null));
            $error = null;
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
        }
        $account->forceFill(['smtp_checked_at' => now(), 'smtp_error' => $error])->save();

        return $error;
    }

    /** Da de alta (o actualiza) el mailer SMTP de la cuenta y devuelve su nombre. */
    private function register(MailAccount $account): string
    {
        $name = 'property-'.$account->property_id;
        config(["mail.mailers.{$name}" => [
            'transport' => 'smtp',
            // ssl: TLS desde el principio (465); tls: STARTTLS (587); none: sin cifrar.
            'scheme' => $account->smtp_encryption === 'ssl' ? 'smtps' : 'smtp',
            'auto_tls' => $account->smtp_encryption !== 'none',
            'host' => $account->smtp_host,
            'port' => $account->smtp_port,
            'username' => $account->smtp_username ?: $account->email,
            'password' => $account->smtp_password,
            'timeout' => 20,
        ]]);
        $root = Mail::getFacadeRoot();
        if (method_exists($root, 'purge')) {
            $root->purge($name); // por si cambió la configuración en esta misma petición
        }

        return $name;
    }
}
