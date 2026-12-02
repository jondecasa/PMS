<?php

namespace App\Tenancy;

use App\Tenancy\Encryption\TenantKeyring;
use App\Tenancy\Models\Tenant;

/** Alta y baja de clientes dentro de esta celda. */
class TenantRegistry
{
    public function __construct(private TenantKeyring $keyring) {}

    public function createLocal(string $id, string $slug, string $name): Tenant
    {
        $tenant = Tenant::create([
            'id' => $id,
            'slug' => $slug,
            'name' => $name,
            'status' => Tenant::ACTIVE,
        ]);

        $this->keyring->generateFor($tenant);

        return $tenant;
    }
}
