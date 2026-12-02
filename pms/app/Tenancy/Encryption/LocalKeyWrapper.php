<?php

namespace App\Tenancy\Encryption;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

class LocalKeyWrapper implements KeyWrapper
{
    private Encrypter $encrypter;

    public function __construct(?string $masterKey, string $appKey, bool $production)
    {
        if (! $masterKey) {
            if ($production) {
                throw new RuntimeException('Falta TENANT_MASTER_KEY: en producción usa un KMS o define una clave maestra propia.');
            }
            $masterKey = $appKey; // solo desarrollo
        }

        $raw = str_starts_with($masterKey, 'base64:') ? base64_decode(substr($masterKey, 7)) : $masterKey;
        $this->encrypter = new Encrypter($raw, 'aes-256-gcm');
    }

    public function wrap(string $dataKey): string
    {
        return $this->encrypter->encryptString(base64_encode($dataKey));
    }

    public function unwrap(string $wrapped): string
    {
        return base64_decode($this->encrypter->decryptString($wrapped));
    }
}
