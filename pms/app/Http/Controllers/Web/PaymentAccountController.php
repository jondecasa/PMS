<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Payments\PaymentAccounts;
use App\Modules\Payments\Providers\RedsysProvider;
use App\Modules\Properties\Models\LegalEntity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Configuración → Cobros a huéspedes: cuenta de cobro de cada sociedad (solo propietario). */
class PaymentAccountController extends Controller
{
    public function __construct(private PaymentAccounts $accounts) {}

    public function connectStripe(Request $request, LegalEntity $entity): Response
    {
        $back = url("/configuracion/cobros/{$entity->id}/stripe/vuelta");

        return Inertia::location($this->accounts->startStripe($entity, $request->user()->email, $back, url("/configuracion/cobros/{$entity->id}/stripe")));
    }

    public function stripeReturn(LegalEntity $entity): RedirectResponse
    {
        $account = PaymentAccount::where('legal_entity_id', $entity->id)->firstOrFail();
        $account = $this->accounts->refreshStripe($account);

        return redirect('/configuracion?tab=cobros')->with($account->isActive() ? 'success' : 'error', $account->isActive()
            ? "Stripe conectado: {$entity->name} ya puede cobrar con tarjeta."
            : 'Stripe aún no permite cobrar con esta cuenta: completa el alta en Stripe.');
    }

    public function saveRedsys(Request $request, LegalEntity $entity): RedirectResponse
    {
        if ($request->boolean('use_test')) {
            $data = ['merchant_code' => RedsysProvider::TEST_CREDENTIALS['merchant_code'], 'terminal' => RedsysProvider::TEST_CREDENTIALS['terminal'],
                'secret' => RedsysProvider::TEST_CREDENTIALS['secret'], 'environment' => 'test'];
        } else {
            $existing = PaymentAccount::where('legal_entity_id', $entity->id)->where('provider', 'redsys')->exists();
            $data = $request->validate([
                'merchant_code' => ['required', 'digits_between:8,10'],
                'terminal' => ['required', 'digits_between:1,3'],
                'secret' => [$existing ? 'nullable' : 'required', 'string', 'min:24', 'max:64', 'regex:/^[A-Za-z0-9+\/=]+$/'],
                'environment' => ['required', 'in:test,live'],
            ], [
                'merchant_code.digits_between' => 'El número de comercio (FUC) son 9 dígitos.',
                'secret.regex' => 'La clave SHA-256 de Redsys tiene letras, números, + / =.',
            ]);
        }

        $this->accounts->saveRedsys($entity, $data);

        return back()->with('success', "Redsys configurado para {$entity->name}.");
    }

    public function disable(LegalEntity $entity): RedirectResponse
    {
        $this->accounts->disable($entity);

        return back()->with('success', "Cobros con tarjeta desactivados para {$entity->name}.");
    }
}
