<?php

namespace App\Http\Controllers\Web;

use App\Directory\Models\DirectoryTenant;
use App\Http\Controllers\Controller;
use App\Modules\Billing\PlatformInvoicer;
use App\Modules\Billing\SubscriptionBilling;
use App\Modules\Billing\SubscriptionCharge;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Método de pago y portal de la suscripción (solo propietario). La
 * suscripción vive en el directorio; con varias celdas, estas llamadas
 * irán al servicio de directorio.
 */
class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionBilling $billing, private TenantContext $context) {}

    public function setup(Request $request): Response
    {
        $t = $this->entry();
        $back = url('/configuracion?tab=suscripcion');

        return Inertia::location($this->billing->startSetup($t, $t->billing_email ?? $request->user()->email, url('/configuracion/suscripcion/metodo-pago/ok'), $back));
    }

    public function setupDone(Request $request): RedirectResponse
    {
        $session = (string) $request->query('session_id');
        if ($session === '') {
            return redirect('/configuracion?tab=suscripcion')->with('error', __('No se completó el alta del método de pago.'));
        }

        $t = $this->entry();
        $this->billing->completeSetup($t, $session);

        return redirect('/configuracion?tab=suscripcion')->with('success', __('Método de pago guardado: :payment_method.', ['payment_method' => $t->fresh()->payment_method]));
    }

    public function portal(): Response
    {
        return Inertia::location($this->billing->portalUrl($this->entry(), url('/configuracion?tab=suscripcion')));
    }

    /** Datos fiscales para la factura de la suscripción. */
    public function details(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'billing_name' => ['required', 'string', 'max:160'],
            'billing_tax_id' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9]{8,20}$/i'],
            'billing_address' => ['nullable', 'string', 'max:200'],
            'billing_country' => ['nullable', 'string', 'size:2'],
        ], ['billing_tax_id.regex' => 'NIF no válido.']);

        $this->entry()->forceFill([
            ...$data,
            'billing_tax_id' => strtoupper($data['billing_tax_id']),
            'billing_country' => strtoupper($data['billing_country'] ?? 'ES'),
        ])->save();

        return back()->with('success', __('Datos de facturación guardados. Se usarán en las próximas facturas.'));
    }

    /** Factura de un cobro de la suscripción, solo lectura (la emite la empresa del PMS). */
    public function invoice(int $charge, PlatformInvoicer $invoicer): \Inertia\Response
    {
        $c = SubscriptionCharge::where('tenant_id', $this->context->require()->id)->findOrFail($charge); // solo las suyas
        $invoice = $invoicer->invoiceOf($c) ?? abort(404);

        $props = InvoiceController::viewProps($invoice);
        $props['invoice']['records'] = []; // los registros Verifactu son internos del emisor

        return Inertia::render('InvoiceView', [
            ...$props,
            'readonly' => true,
            'back_url' => '/configuracion?tab=suscripcion',
        ]);
    }

    private function entry(): DirectoryTenant
    {
        return DirectoryTenant::findOrFail($this->context->require()->id);
    }
}
