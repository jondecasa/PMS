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
        $this->store($tenant, Encrypter::generateKey(config('tenancy.cipher')));
    }

    /** Guarda una clave de datos ya existente (cliente traído de otra celda), envuelta con la clave maestra de esta. */
    public function store(Tenant $tenant, string $dataKey): void
    {
        $tenant->forceFill(['wrapped_key' => $this->wrapper->wrap($dataKey, $tenant->id)])->save();
        unset($this->cache[$tenant->id]);
    }

    /** Clave de datos en claro: solo para trasladar el cliente a otra celda o volver a envolverla. */
    public function dataKey(string $tenantId): string
    {
        $wrapped = Tenant::whereKey($tenantId)->value('wrapped_key');
        if (! $wrapped) {
            throw new RuntimeException("El cliente {$tenantId} no tiene clave de datos (¿destruida?).");
        }

        return $this->wrapper->unwrap($wrapped, $tenantId);
    }

    /**
     * Vuelve a envolver la clave del cliente con la clave maestra actual (tras
     * rotarla o al pasar de la local a un KMS). Los datos no cambian.
     */
    public function rewrap(Tenant $tenant): void
    {
        $this->store($tenant, $this->dataKey($tenant->id));
    }

    public function encrypterFor(string $tenantId): Encrypter
    {
        if (isset($this->cache[$tenantId])) {
            return $this->cache[$tenantId];
        }

        return $this->cache[$tenantId] = new Encrypter($this->dataKey($tenantId), config('tenancy.cipher'));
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
