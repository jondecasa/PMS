<?php

namespace App\Tenancy\Encryption;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Clave maestra en el entorno (TENANT_MASTER_KEY). Para rotarla: la nueva en
 * TENANT_MASTER_KEY, las anteriores en TENANT_MASTER_KEY_PREVIOUS (separadas
 * por comas) y `php artisan tenancy:rewrap-keys`.
 */
class LocalKeyWrapper implements KeyWrapper
{
    private Encrypter $encrypter;

    /** @param  array<int, string>  $previous */
    public function __construct(?string $masterKey, string $appKey, bool $production, array $previous = [])
    {
        if (! $masterKey) {
            if ($production) {
                throw new RuntimeException('Falta TENANT_MASTER_KEY: en producción usa un KMS o define una clave maestra propia.');
            }
            $masterKey = $appKey; // solo desarrollo
        }

        $this->encrypter = (new Encrypter(self::raw($masterKey), 'aes-256-gcm'))
            ->previousKeys(array_map(self::raw(...), array_values(array_filter($previous))));
    }

    public function wrap(string $dataKey, string $tenantId): string
    {
        return $this->encrypter->encryptString(base64_encode($dataKey));
    }

    public function unwrap(string $wrapped, string $tenantId): string
    {
        return base64_decode($this->encrypter->decryptString($wrapped));
    }

    private static function raw(string $key): string
    {
        $key = trim($key);

        return str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key;
    }
}
