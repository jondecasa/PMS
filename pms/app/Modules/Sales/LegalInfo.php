<?php

namespace App\Modules\Sales;

use App\Modules\Properties\Models\LegalEntity;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;

/**
 * Datos del titular de la web (aviso legal y privacidad): los de config/legal.php
 * y, para lo que falte, los de la sociedad emisora de la plataforma.
 */
class LegalInfo
{
    public const REQUIRED = ['name', 'tax_id', 'address', 'email'];

    public function __construct(private TenantContext $context) {}

    /** @return array{name: ?string, tax_id: ?string, address: ?string, email: ?string, registry: ?string, missing: array<int, string>} */
    public function get(): array
    {
        $entity = $this->issuer();
        $info = [
            'name' => config('legal.name') ?: $entity['name'] ?? null,
            'tax_id' => config('legal.tax_id') ?: $entity['tax_id'] ?? null,
            'address' => config('legal.address') ?: $entity['address'] ?? null,
            'email' => config('legal.email') ?: ($entity['email'] ?? null) ?: config('sales.email'),
            'registry' => config('legal.registry') ?: null,
        ];
        // Datos de relleno del entorno de demo («PENDIENTE…», B00000000): cuentan como vacíos.
        foreach (['name', 'tax_id'] as $k) {
            if ($info[$k] && (str_starts_with($info[$k], 'PENDIENTE') || $info[$k] === 'B00000000')) {
                $info[$k] = null;
            }
        }

        return $info + ['missing' => array_values(array_filter(self::REQUIRED, fn ($k) => blank($info[$k])))];
    }

    /** @return array{name: ?string, tax_id: ?string, address: ?string, email: ?string}|array{} */
    private function issuer(): array
    {
        $tenant = Tenant::where('slug', config('billing.issuer.tenant'))->first();
        if (! $tenant) {
            return [];
        }

        return $this->context->run($tenant, function () {
            $e = LegalEntity::orderBy('created_at')->first();
            if (! $e) {
                return [];
            }
            $place = trim(implode(' ', array_filter([$e->postal_code, $e->city])));

            return [
                'name' => $e->name,
                'tax_id' => $e->tax_id,
                'address' => implode(', ', array_filter([$e->address, $place, $e->province])) ?: null,
                'email' => $e->email ?? null,
            ];
        });
    }
}
