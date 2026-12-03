<?php

namespace App\Modules\Payments;

use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use Illuminate\Support\Facades\DB;

/**
 * Alta y cambio de cuentas de cobro (Stripe Connect o Redsys): la general de
 * cada sociedad ($property = null) o la propia de un alojamiento, que manda
 * sobre la de su sociedad.
 */
class PaymentAccounts
{
    /** Cuenta existente (o nueva, sin guardar) de la sociedad o del alojamiento. */
    public function find(LegalEntity $entity, ?Property $property = null): ?PaymentAccount
    {
        return $property
            ? PaymentAccount::where('property_id', $property->id)->first()
            : PaymentAccount::where('legal_entity_id', $entity->id)->whereNull('property_id')->first();
    }

    private function findOrNew(LegalEntity $entity, ?Property $property): PaymentAccount
    {
        return $this->find($entity, $property) ?? new PaymentAccount(['legal_entity_id' => $entity->id, 'property_id' => $property?->id]);
    }

    /** Crea (si hace falta) la cuenta Stripe Standard y devuelve la URL de alta en Stripe. */
    public function startStripe(LegalEntity $entity, ?Property $property, string $email, string $returnUrl, string $refreshUrl): string
    {
        $stripe = GuestPayments::stripe();
        $account = $this->findOrNew($entity, $property);

        if ($account->provider !== 'stripe' || ! $account->stripe_account_id) {
            $acctId = $stripe->createAccount($email, $property?->name ?? $entity->name, array_filter([
                'tenant_id' => $entity->tenant_id, 'legal_entity_id' => $entity->id, 'property_id' => $property?->id,
            ]));
            $account->fill([
                'provider' => 'stripe', 'status' => 'pending', 'stripe_account_id' => $acctId,
                'redsys_merchant_code' => null, 'redsys_terminal' => null, 'redsys_secret' => null,
                'environment' => config('services.stripe.secret') && str_starts_with(config('services.stripe.secret'), 'sk_live') ? 'live' : 'test',
            ])->save();
            // Para enrutar los webhooks de Connect (solo traen el id de cuenta) al cliente correcto.
            DB::connection('directory')->table('connected_accounts')->updateOrInsert(
                ['stripe_account_id' => $acctId],
                ['tenant_id' => $entity->tenant_id, 'cell_id' => config('cells.id'), 'updated_at' => now(), 'created_at' => now()],
            );
        }

        return $stripe->onboardingUrl($account->stripe_account_id, $returnUrl, $refreshUrl);
    }

    /** Tras volver del alta (o por webhook account.updated): activa si Stripe ya permite cobrar. */
    public function refreshStripe(PaymentAccount $account): PaymentAccount
    {
        if ($account->provider === 'stripe' && $account->stripe_account_id) {
            $ready = GuestPayments::stripe()->accountReady($account->stripe_account_id);
            $account->forceFill(['status' => $ready ? 'active' : 'pending'])->save();
        }

        return $account;
    }

    /** @param  array{merchant_code: string, terminal: string, secret: ?string, environment: string}  $data */
    public function saveRedsys(LegalEntity $entity, ?Property $property, array $data): PaymentAccount
    {
        $account = $this->findOrNew($entity, $property);
        $account->fill([
            'provider' => 'redsys',
            'status' => 'active',
            'stripe_account_id' => null,
            'redsys_merchant_code' => $data['merchant_code'],
            'redsys_terminal' => $data['terminal'],
            'environment' => $data['environment'],
        ]);
        if (! empty($data['secret'])) {
            $account->redsys_secret = $data['secret']; // se cifra con la clave del cliente
        }
        $account->save();

        return $account;
    }

    /** Desactiva la cuenta. Si es la de un alojamiento, vuelve a cobrar en la de su sociedad. */
    public function disable(LegalEntity $entity, ?Property $property = null): void
    {
        $this->find($entity, $property)?->forceFill(['status' => 'disabled'])->save();
    }
}
