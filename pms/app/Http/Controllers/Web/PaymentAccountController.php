<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Payments\PaymentAccounts;
use App\Modules\Payments\Providers\RedsysProvider;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Configuración → Cobros a huéspedes (solo propietario): la cuenta de cobro
 * general de cada sociedad y, opcionalmente, una propia por alojamiento.
 */
class PaymentAccountController extends Controller
{
    public function __construct(private PaymentAccounts $accounts) {}

    // ---------- cuenta general de la sociedad ----------

    public function connectStripe(Request $request, LegalEntity $entity): Response
    {
        return $this->stripe($request, $entity, null, "/configuracion/cobros/{$entity->id}");
    }

    public function stripeReturn(LegalEntity $entity): RedirectResponse
    {
        return $this->afterStripe($entity, null);
    }

    public function saveRedsys(Request $request, LegalEntity $entity): RedirectResponse
    {
        return $this->redsys($request, $entity, null);
    }

    public function disable(LegalEntity $entity): RedirectResponse
    {
        $this->accounts->disable($entity);

        return back()->with('success', __('Cobros con tarjeta desactivados para :name.', ['name' => $entity->name]));
    }

    // ---------- cuenta propia de un alojamiento ----------

    public function connectStripeForProperty(Request $request, Property $property): Response
    {
        return $this->stripe($request, $this->entityOf($property), $property, "/configuracion/cobros/alojamiento/{$property->id}");
    }

    public function stripeReturnForProperty(Property $property): RedirectResponse
    {
        return $this->afterStripe($this->entityOf($property), $property);
    }

    public function saveRedsysForProperty(Request $request, Property $property): RedirectResponse
    {
        return $this->redsys($request, $this->entityOf($property), $property);
    }

    public function disableForProperty(Property $property): RedirectResponse
    {
        $this->accounts->disable($this->entityOf($property), $property);

        return back()->with('success', __(':name vuelve a cobrar en la cuenta de su sociedad.', ['name' => $property->name]));
    }

    // ---------- comunes ----------

    private function entityOf(Property $property): LegalEntity
    {
        return LegalEntity::find($property->legal_entity_id)
            ?? abort(422, 'Asigna antes una sociedad fiscal a este alojamiento.');
    }

    private function stripe(Request $request, LegalEntity $entity, ?Property $property, string $base): Response
    {
        return Inertia::location($this->accounts->startStripe($entity, $property, $request->user()->email, url("{$base}/stripe/vuelta"), url("{$base}/stripe")));
    }

    private function afterStripe(LegalEntity $entity, ?Property $property): RedirectResponse
    {
        $account = $this->accounts->find($entity, $property) ?? abort(404);
        $account = $this->accounts->refreshStripe($account);
        $who = $property?->name ?? $entity->name;

        return redirect('/configuracion?tab=cobros')->with($account->isActive() ? 'success' : 'error', $account->isActive()
            ? "Stripe conectado: {$who} ya puede cobrar con tarjeta."
            : 'Stripe aún no permite cobrar con esta cuenta: completa el alta en Stripe.');
    }

    private function redsys(Request $request, LegalEntity $entity, ?Property $property): RedirectResponse
    {
        if ($request->boolean('use_test')) {
            $data = ['merchant_code' => RedsysProvider::TEST_CREDENTIALS['merchant_code'], 'terminal' => RedsysProvider::TEST_CREDENTIALS['terminal'],
                'secret' => RedsysProvider::TEST_CREDENTIALS['secret'], 'environment' => 'test'];
        } else {
            $existing = $this->accounts->find($entity, $property)?->provider === 'redsys';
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

        $this->accounts->saveRedsys($entity, $property, $data);

        return back()->with('success', __('Redsys configurado para :name.', ['name' => $property?->name ?? $entity->name]));
    }
}
