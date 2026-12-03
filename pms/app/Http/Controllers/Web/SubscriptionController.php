<?php

namespace App\Http\Controllers\Web;

use App\Directory\Models\DirectoryTenant;
use App\Http\Controllers\Controller;
use App\Modules\Billing\SubscriptionBilling;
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
            return redirect('/configuracion?tab=suscripcion')->with('error', 'No se completó el alta del método de pago.');
        }

        $t = $this->entry();
        $this->billing->completeSetup($t, $session);

        return redirect('/configuracion?tab=suscripcion')->with('success', "Método de pago guardado: {$t->fresh()->payment_method}.");
    }

    public function portal(): Response
    {
        return Inertia::location($this->billing->portalUrl($this->entry(), url('/configuracion?tab=suscripcion')));
    }

    private function entry(): DirectoryTenant
    {
        return DirectoryTenant::findOrFail($this->context->require()->id);
    }
}
