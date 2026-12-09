<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Mail\Inbox\Inbox;
use App\Modules\Mail\Inbox\InboxReader;
use App\Modules\Mail\MailAlerts;
use App\Modules\Mail\Models\MailAccount;
use App\Modules\Mail\Models\MailAlert;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Mail\PropertyMailer;
use App\Modules\Properties\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Configuración → Correo: cuenta de correo de cada alojamiento (salida SMTP y
 * entrada IMAP), alertas al equipo y emails recibidos. Las plantillas de los
 * emails al huésped son GuestEmailsController.
 */
class MailController extends Controller
{
    /** Datos de la pestaña (prop diferida de Configuración). Nunca incluye contraseñas. */
    public static function data(): array
    {
        $alerts = app(MailAlerts::class);

        return [
            'encryptions' => MailAccount::ENCRYPTIONS,
            'alert_kinds' => collect(MailAlerts::KINDS)->map(fn ($l) => __($l)),
            'properties' => Property::orderBy('name')->get()->map(function (Property $p) use ($alerts) {
                $a = MailAccount::where('property_id', $p->id)->first();

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'account' => $a ? [
                        ...$a->only('email', 'from_name', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'imap_enabled', 'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_folder', 'smtp_error', 'imap_error'),
                        'has_smtp_password' => filled($a->smtp_password),
                        'has_imap_password' => filled($a->imap_password),
                        'smtp_checked_at' => $a->smtp_checked_at?->toIso8601String(),
                        'imap_checked_at' => $a->imap_checked_at?->toIso8601String(),
                    ] : null,
                    'suggested_recipients' => MailAlerts::suggested($p),
                    'alerts' => collect(array_keys(MailAlerts::KINDS))->map(fn (string $k) => ['kind' => $k, ...$alerts->rule($p->id, $k)->only('enabled', 'recipients')])->values(),
                    'unread' => MailMessage::where('property_id', $p->id)->where('direction', 'in')->whereNull('read_at')->count(),
                    'messages' => MailMessage::with('reservation:id,code,holder_name')->where('property_id', $p->id)->where('direction', 'in')->latest('received_at')->limit(30)->get()
                        ->map(fn (MailMessage $m) => [
                            'id' => $m->id, 'from_email' => $m->from_email, 'from_name' => $m->from_name, 'subject' => $m->subject,
                            'body' => mb_substr((string) $m->body, 0, 5000), 'received_at' => $m->received_at->toIso8601String(), 'read' => (bool) $m->read_at,
                            'reservation' => $m->reservation ? $m->reservation->only('id', 'code', 'holder_name') : null,
                        ]),
                ];
            }),
        ];
    }

    public function saveAccount(Request $request, Property $property): RedirectResponse
    {
        $account = MailAccount::firstOrNew(['property_id' => $property->id]);
        $host = ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'];
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'from_name' => ['nullable', 'string', 'max:120'],
            'smtp_host' => $host,
            'smtp_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'smtp_encryption' => ['required', Rule::in(MailAccount::ENCRYPTIONS)],
            'smtp_username' => ['nullable', 'string', 'max:190'],
            // Vacía = se queda la que había (nunca se manda al navegador).
            'smtp_password' => [$account->exists && filled($account->smtp_password) ? 'nullable' : 'required', 'string', 'max:500'],
            'imap_enabled' => ['boolean'],
            'imap_host' => ['required_if:imap_enabled,true', 'nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.-]+$/'],
            'imap_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'imap_encryption' => ['required', Rule::in(MailAccount::ENCRYPTIONS)],
            'imap_username' => ['nullable', 'string', 'max:190'],
            'imap_password' => ['nullable', 'string', 'max:500'],
            'imap_same_password' => ['boolean'],
            'imap_folder' => ['nullable', 'string', 'max:120'],
        ], ['smtp_password.required' => __('Indica la contraseña del correo.')]);

        $smtpPassword = filled($data['smtp_password'] ?? null) ? $data['smtp_password'] : $account->smtp_password;
        $imapPassword = match (true) {
            (bool) ($data['imap_same_password'] ?? false) => $smtpPassword,
            filled($data['imap_password'] ?? null) => $data['imap_password'],
            default => $account->imap_password,
        };
        $serverChanged = $account->exists && ($account->imap_host !== ($data['imap_host'] ?? null) || $account->imap_folder !== ($data['imap_folder'] ?: 'INBOX'));
        $account->fill([
            ...collect($data)->except('smtp_password', 'imap_password', 'imap_same_password')->all(),
            'email' => strtolower($data['email']),
            'imap_folder' => $data['imap_folder'] ?: 'INBOX',
            'imap_enabled' => (bool) ($data['imap_enabled'] ?? false),
        ]);
        $account->smtp_password = $smtpPassword;
        $account->imap_password = $imapPassword;
        if ($serverChanged) {
            $account->imap_last_uid = null; // otro buzón: se empieza por los últimos días
        }
        if ($account->isDirty(['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'email'])) {
            $account->smtp_error = null;
            $account->smtp_checked_at = null;
        }
        $account->save();
        if ($request->user() && $request->boolean('test')) {
            return $this->testSmtp($request, $property, app(PropertyMailer::class));
        }

        return back()->with('success', __('Cuenta de correo guardada. Envía un email de prueba para comprobarla.'));
    }

    public function deleteAccount(Property $property): RedirectResponse
    {
        MailAccount::where('property_id', $property->id)->delete();

        return back()->with('success', __('Cuenta de correo quitada: los emails vuelven a salir desde el correo de Kaku.'));
    }

    /** Email de prueba al usuario que lo pide. */
    public function testSmtp(Request $request, Property $property, PropertyMailer $mailer): RedirectResponse
    {
        $account = MailAccount::where('property_id', $property->id)->firstOrFail();
        $error = $mailer->test($account, $request->user()->email);

        return $error
            ? back()->with('error', __('No se pudo enviar: :error', ['error' => $error]))
            : back()->with('success', __('Email de prueba enviado a :email desde :from.', ['email' => $request->user()->email, 'from' => $account->email]));
    }

    /** Entra en el buzón y descarga lo nuevo. */
    public function testImap(Property $property, InboxReader $reader, Inbox $inbox): RedirectResponse
    {
        $account = MailAccount::where('property_id', $property->id)->firstOrFail();
        if (! $account->imap_enabled) {
            return back()->with('error', __('Activa primero la lectura del buzón.'));
        }
        try {
            $reader->check($account);
        } catch (\Throwable $e) {
            $account->forceFill(['imap_checked_at' => now(), 'imap_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return back()->with('error', __('No se pudo entrar en el buzón: :error', ['error' => $account->imap_error]));
        }
        $n = $inbox->sync($account);

        return $account->fresh()->imap_error
            ? back()->with('error', __('No se pudo leer el buzón: :error', ['error' => $account->fresh()->imap_error]))
            : back()->with('success', trans_choice('{0} Buzón conectado. No hay emails nuevos.|{1} Buzón conectado: 1 email nuevo.|[2,*] Buzón conectado: :count emails nuevos.', $n));
    }

    public function saveAlert(Request $request, Property $property, string $kind): RedirectResponse
    {
        abort_unless(isset(MailAlerts::KINDS[$kind]), 404);
        $data = $request->validate([
            'enabled' => ['boolean'],
            'recipients' => ['nullable', 'string', 'max:500', function ($a, $v, $fail) {
                foreach (array_filter(array_map('trim', explode(',', (string) $v))) as $e) {
                    filter_var($e, FILTER_VALIDATE_EMAIL) || $fail(__(':email no es un email válido.', ['email' => $e]));
                }
            }],
        ]);
        if (($data['enabled'] ?? false) && blank($data['recipients'] ?? null)) {
            return back()->withErrors(['recipients' => __('Indica a quién avisar.')]);
        }
        MailAlert::updateOrCreate(['property_id' => $property->id, 'kind' => $kind], [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'recipients' => implode(', ', array_filter(array_map('trim', explode(',', (string) ($data['recipients'] ?? ''))))),
        ]);

        return back()->with('success', __('Alerta guardada.'));
    }

    public function markRead(Request $request, MailMessage $message): RedirectResponse
    {
        $message->forceFill(['read_at' => $request->boolean('read', true) ? now() : null])->save();

        return back();
    }
}
