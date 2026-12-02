<?php

namespace App\Tenancy\Encryption;

use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Cast para columnas sensibles: se cifran con la clave del cliente dueño de
 * la fila. Uso: protected $casts = ['document_number' => TenantEncrypted::class];
 */
class TenantEncrypted implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->encrypter($model, $attributes)->decryptString($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return $this->encrypter($model, $attributes)->encryptString((string) $value);
    }

    private function encrypter(Model $model, array $attributes): \Illuminate\Encryption\Encrypter
    {
        $active = app(TenantContext::class)->require($model::class.' (dato cifrado)')->id;
        $owner = $attributes['tenant_id'] ?? $active;
        if ($owner !== $active) {
            throw CrossTenantAccess::for($model::class, $owner, $active);
        }

        return app(TenantKeyring::class)->encrypterFor($owner);
    }
}
