<?php

namespace App\Tenancy\Encryption\Kms;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * HashiCorp Vault (u OpenBao), motor Transit: cifra y descifra con una clave
 * que no sale de Vault. Sirve en cualquier nube o en servidores propios.
 * Rotar la clave en Vault no obliga a nada: las claves envueltas antiguas
 * se siguen pudiendo abrir, y `tenancy:rewrap-keys` las pasa a la nueva versión.
 */
class VaultTransit implements KmsClient
{
    public function __construct(
        private string $address,
        private string $token,
        private string $key,
        private string $mount = 'transit',
        private ?string $namespace = null,
        private int $timeout = 10,
    ) {
        if ($address === '' || $token === '' || $key === '') {
            throw new RuntimeException('Vault: faltan TENANT_KMS_VAULT_ADDR, TENANT_KMS_VAULT_TOKEN o TENANT_KMS_VAULT_KEY.');
        }
    }

    public function name(): string
    {
        return 'vault';
    }

    public function encrypt(string $plaintext, string $tenantId): string
    {
        return $this->call('encrypt', ['plaintext' => base64_encode($plaintext)])['ciphertext'];
    }

    public function decrypt(string $ciphertext, string $tenantId): string
    {
        return base64_decode($this->call('decrypt', ['ciphertext' => $ciphertext])['plaintext']);
    }

    private function call(string $op, array $payload): array
    {
        $url = rtrim($this->address, '/').'/v1/'.trim($this->mount, '/')."/{$op}/".rawurlencode($this->key);
        $response = Http::withHeaders(array_filter(['X-Vault-Token' => $this->token, 'X-Vault-Namespace' => $this->namespace]))
            ->acceptJson()->timeout($this->timeout)->post($url, $payload);
        if (! $response->successful() || ! is_array($response->json('data'))) {
            throw new RuntimeException("Vault {$op}: HTTP {$response->status()} ".implode(' · ', (array) $response->json('errors', [])));
        }

        return $response->json('data');
    }
}
