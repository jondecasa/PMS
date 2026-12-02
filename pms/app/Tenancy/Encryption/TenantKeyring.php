<?php

namespace App\Tenancy\Encryption;

use App\Tenancy\Models\Tenant;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Una clave de datos por cliente, guardada envuelta por la clave maestra.
 * Las claves desenvueltas solo viven en memoria durante la petición o el trabajo.
 *
 * Borrar la clave de un cliente deja ilegibles todos sus datos cifrados
 * (borrado criptográfico), útil al cumplir el plazo de conservación.
 */
class TenantKeyring
{
    /** @var array<string, Encrypter> */
    private array $cache = [];

    public function __construct(private KeyWrapper $wrapper) {}

    public function generateFor(Tenant $tenant): void
    {
        $key = Encrypter::generateKey(config('tenancy.cipher'));
        $tenant->forceFill(['wrapped_key' => $this->wrapper->wrap($key)])->save();
        unset($this->cache[$tenant->id]);
    }

    public function encrypterFor(string $tenantId): Encrypter
    {
        if (isset($this->cache[$tenantId])) {
            return $this->cache[$tenantId];
        }

        $wrapped = Tenant::whereKey($tenantId)->value('wrapped_key');
        if (! $wrapped) {
            throw new RuntimeException("El cliente {$tenantId} no tiene clave de datos (¿destruida?).");
        }

        return $this->cache[$tenantId] = new Encrypter($this->wrapper->unwrap($wrapped), config('tenancy.cipher'));
    }

    public function destroy(Tenant $tenant): void
    {
        $tenant->forceFill(['wrapped_key' => null])->save();
        unset($this->cache[$tenant->id]);
    }

    public function flush(): void
    {
        $this->cache = [];
    }
}
