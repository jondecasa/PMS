<?php

namespace App\Tenancy\Encryption;

use App\Tenancy\Encryption\Kms\KmsClient;
use RuntimeException;

/**
 * Claves de cliente envueltas por un KMS. La clave envuelta lleva delante
 * el servicio («kms:aws:…», «kms:vault:…»). Las que aún están envueltas con
 * la clave maestra local (sin prefijo) se siguen abriendo con ella, para
 * pasar de local a KMS con `php artisan tenancy:rewrap-keys`.
 */
class KmsKeyWrapper implements KeyWrapper
{
    public function __construct(private KmsClient $kms, private ?KeyWrapper $legacy = null) {}

    public function wrap(string $dataKey, string $tenantId): string
    {
        return 'kms:'.$this->kms->name().':'.$this->kms->encrypt($dataKey, $tenantId);
    }

    public function unwrap(string $wrapped, string $tenantId): string
    {
        if (! str_starts_with($wrapped, 'kms:')) {
            if (! $this->legacy) {
                throw new RuntimeException("La clave del cliente {$tenantId} está envuelta con la clave maestra local y no hay TENANT_MASTER_KEY para abrirla.");
            }

            return $this->legacy->unwrap($wrapped, $tenantId);
        }
        [, $name, $ciphertext] = explode(':', $wrapped, 3) + [null, null, null];
        if ($name !== $this->kms->name()) {
            throw new RuntimeException("La clave del cliente {$tenantId} está envuelta con otro KMS ({$name}).");
        }

        return $this->kms->decrypt($ciphertext, $tenantId);
    }
}
