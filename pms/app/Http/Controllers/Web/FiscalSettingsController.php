<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\TicketBai\Certificate;
use App\Modules\Invoicing\TicketBai\Sender;
use App\Modules\Invoicing\TicketBai\Territory;
use App\Modules\Properties\Models\LegalEntity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sistema fiscal de cada sociedad: Verifactu o TicketBAI (con su territorio y
 * su certificado de firma). Solo administradores.
 */
class FiscalSettingsController extends Controller
{
    public function update(Request $request, LegalEntity $entity): RedirectResponse
    {
        $data = $request->validate([
            'tax_system' => ['required', Rule::in(['verifactu', 'ticketbai'])],
            'tbai_territory' => ['nullable', 'required_if:tax_system,ticketbai', Rule::in(Territory::ALL)],
            'tbai_epigrafe' => ['nullable', 'regex:/^\d{1,7}$/'],
        ], ['tbai_territory.required_if' => __('Elige el territorio foral.'), 'tbai_epigrafe.regex' => __('El epígrafe son solo cifras (hasta 7).')]);

        // Con facturas emitidas, el sistema no cambia: la cadena de registros ya está empezada.
        if ($data['tax_system'] !== $entity->tax_system && Invoice::where('legal_entity_id', $entity->id)->exists()) {
            throw ValidationException::withMessages(['tax_system' => __('La sociedad ya tiene facturas emitidas: no se puede cambiar de sistema fiscal.')]);
        }
        if ($data['tax_system'] === 'ticketbai' && $data['tbai_territory'] !== $entity->tbai_territory
            && Invoice::where('legal_entity_id', $entity->id)->exists() && $entity->usesTicketBai()) {
            throw ValidationException::withMessages(['tbai_territory' => __('La sociedad ya tiene facturas emitidas: no se puede cambiar de territorio.')]);
        }
        // Bizkaia, modelo 140 (personas físicas y atribución de rentas): cada factura lleva el epígrafe del IAE.
        $model140 = $data['tax_system'] === 'ticketbai' && $data['tbai_territory'] === 'bizkaia' && Sender::lroeModel($entity->tax_id) === '140';
        if ($model140 && empty($data['tbai_epigrafe'])) {
            throw ValidationException::withMessages(['tbai_epigrafe' => __('En Bizkaia, con este NIF se presenta el modelo 140: indica el epígrafe del IAE de la actividad.')]);
        }

        $entity->update([
            'tax_system' => $data['tax_system'],
            'tbai_territory' => $data['tax_system'] === 'ticketbai' ? $data['tbai_territory'] : null,
            'tbai_epigrafe' => $model140 ? $data['tbai_epigrafe'] : null,
        ]);

        return back()->with('success', $entity->usesTicketBai()
            ? __(':name factura con TicketBAI (:territory).', ['name' => $entity->name, 'territory' => Territory::LABELS[$entity->tbai_territory]])
            : __(':name factura con Verifactu.', ['name' => $entity->name]));
    }

    /**
     * Credenciales del servicio web de SES.Hospedajes de la sociedad (arrendador).
     * La contraseña se guarda cifrada; vacía = se mantiene la que había.
     */
    public function updateSes(Request $request, LegalEntity $entity): RedirectResponse
    {
        $data = $request->validate([
            'ses_landlord_code' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            'ses_ws_user' => ['nullable', 'required_with:ses_landlord_code', 'string', 'max:50'],
            'ses_ws_password' => ['nullable', 'string', 'max:200'],
            'ses_bookings' => ['nullable', 'in:off,direct,all'],
        ], ['ses_landlord_code.regex' => __('El código de arrendador tiene 10 dígitos.')]);

        $data += ['ses_landlord_code' => null, 'ses_ws_user' => null, 'ses_ws_password' => null];
        $entity->update(['ses_bookings' => $data['ses_bookings'] ?? $entity->ses_bookings ?? 'direct']);
        if (! $data['ses_landlord_code']) {
            $entity->update(['ses_landlord_code' => null, 'ses_ws_user' => null, 'ses_ws_password' => null]);

            return back()->with('success', __('Credenciales de SES.Hospedajes de :name borradas.', ['name' => $entity->name]));
        }
        if (! $entity->ses_ws_password && ! $data['ses_ws_password']) {
            throw ValidationException::withMessages(['ses_ws_password' => __('Falta la contraseña del servicio web.')]);
        }

        $entity->update(array_filter([
            'ses_landlord_code' => $data['ses_landlord_code'],
            'ses_ws_user' => $data['ses_ws_user'],
            'ses_ws_password' => $data['ses_ws_password'] ?: null,
        ]));

        return back()->with('success', __('Credenciales de SES.Hospedajes de :name guardadas.', ['name' => $entity->name]));
    }

    public function storeCertificate(Request $request, LegalEntity $entity): RedirectResponse
    {
        $request->validate([
            'certificate' => ['required', 'file', 'max:100'],
            'password' => ['nullable', 'string', 'max:200'],
        ], ['certificate.required' => __('Elige el fichero del certificado (.p12 o .pfx).')]);

        $p12 = (string) file_get_contents($request->file('certificate')->getRealPath());
        $password = (string) $request->input('password', '');
        $cert = Certificate::fromPkcs12($p12, $password)
            ?? throw ValidationException::withMessages(['certificate' => __('No se puede abrir el certificado: revisa el fichero y la contraseña.')]);
        $info = $cert->info();
        if ($info['valid_to'] < now()->toDateString()) {
            throw ValidationException::withMessages(['certificate' => __('El certificado caducó el :date.', ['date' => $info['valid_to']])]);
        }

        $this->saveCertificate($entity, $p12, $password, $info + ['test' => false]);
        $warning = $info['tax_id'] && $info['tax_id'] !== $entity->tax_id
            ? ' '.__('Atención: el certificado es de :cert y la sociedad tiene NIF :entity.', ['cert' => $info['tax_id'], 'entity' => $entity->tax_id])
            : '';

        return back()->with('success', __('Certificado de :subject guardado (caduca el :date).', ['subject' => $info['subject'], 'date' => $info['valid_to']]).$warning);
    }

    /** Certificado autofirmado para probar en modo simulado (ni las diputaciones ni la AEAT lo aceptan). */
    public function testCertificate(LegalEntity $entity): RedirectResponse
    {
        abort_unless(config($entity->usesTicketBai() ? 'ticketbai.mode' : 'verifactu.mode') === 'simulated', 403);
        ['p12' => $p12, 'password' => $password] = Certificate::selfSigned($entity->name, (string) $entity->tax_id);
        $this->saveCertificate($entity, $p12, $password, Certificate::fromPkcs12($p12, $password)->info() + ['test' => true]);

        return back()->with('success', __('Certificado de pruebas generado. Solo sirve en modo simulado.'));
    }

    public function destroyCertificate(LegalEntity $entity): RedirectResponse
    {
        $entity->update(['tbai_certificate' => null, 'tbai_certificate_password' => null, 'tbai_certificate_info' => null]);

        return back()->with('success', __('Certificado eliminado.'));
    }

    private function saveCertificate(LegalEntity $entity, string $p12, string $password, array $info): void
    {
        $entity->update([
            'tbai_certificate' => base64_encode($p12),
            'tbai_certificate_password' => $password,
            'tbai_certificate_info' => $info,
        ]);
    }
}
