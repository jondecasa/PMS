<?php

namespace App\Tenancy\Encryption\Kms;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * AWS KMS por su API JSON (Encrypt / Decrypt), firmada con Signature
 * Version 4, sin el SDK. La clave del cliente va con el contexto de cifrado
 * {"kaku_tenant": id}: solo se desenvuelve pidiéndola para ese cliente, y
 * CloudTrail registra cada uso con el id.
 */
class AwsKms implements KmsClient
{
    public function __construct(
        private string $region,
        private string $keyId,
        private string $accessKey,
        private string $secretKey,
        private ?string $sessionToken = null,
        private ?string $endpoint = null,
        private int $timeout = 10,
    ) {
        if ($region === '' || $keyId === '' || $accessKey === '' || $secretKey === '') {
            throw new RuntimeException('AWS KMS: faltan TENANT_KMS_AWS_REGION, TENANT_KMS_AWS_KEY_ID o las credenciales (AWS_ACCESS_KEY_ID y AWS_SECRET_ACCESS_KEY).');
        }
    }

    public function name(): string
    {
        return 'aws';
    }

    public function encrypt(string $plaintext, string $tenantId): string
    {
        return $this->call('Encrypt', [
            'KeyId' => $this->keyId,
            'Plaintext' => base64_encode($plaintext),
            'EncryptionContext' => ['kaku_tenant' => $tenantId],
        ])['CiphertextBlob'];
    }

    public function decrypt(string $ciphertext, string $tenantId): string
    {
        return base64_decode($this->call('Decrypt', [
            'KeyId' => $this->keyId,
            'CiphertextBlob' => $ciphertext,
            'EncryptionContext' => ['kaku_tenant' => $tenantId],
        ])['Plaintext']);
    }

    private function call(string $action, array $payload): array
    {
        $url = $this->endpoint ?: "https://kms.{$this->region}.amazonaws.com/";
        $body = json_encode($payload);
        $headers = self::sign('POST', $url, [
            'Content-Type' => 'application/x-amz-json-1.1',
            'X-Amz-Target' => "TrentService.{$action}",
        ], $body, $this->region, 'kms', $this->accessKey, $this->secretKey, $this->sessionToken, new DateTimeImmutable('now'));

        $response = Http::withHeaders($headers)->withBody($body, 'application/x-amz-json-1.1')->timeout($this->timeout)->post($url);
        if (! $response->successful()) {
            // Solo el tipo y el mensaje de AWS: nunca la petición, que lleva la clave.
            throw new RuntimeException("AWS KMS {$action}: ".($response->json('__type') ?? 'HTTP '.$response->status()).' '.($response->json('message') ?? $response->json('Message') ?? ''));
        }

        return $response->json();
    }

    /**
     * Firma AWS Signature Version 4. Devuelve las cabeceras que hay que
     * enviar (las dadas más Host, X-Amz-Date, el token si lo hay y
     * Authorization).
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    public static function sign(string $method, string $url, array $headers, string $body, string $region, string $service,
        string $accessKey, string $secretKey, ?string $sessionToken, DateTimeInterface $now): array
    {
        $parts = parse_url($url);
        $time = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC'));
        $amzDate = $time->format('Ymd\THis\Z');
        $date = $time->format('Ymd');

        $headers['Host'] = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $headers['X-Amz-Date'] = $amzDate;
        if ($sessionToken) {
            $headers['X-Amz-Security-Token'] = $sessionToken;
        }

        $canonical = [];
        foreach ($headers as $k => $v) {
            $canonical[strtolower($k)] = preg_replace('/\s+/', ' ', trim($v));
        }
        ksort($canonical);
        $signedHeaders = implode(';', array_keys($canonical));

        parse_str($parts['query'] ?? '', $query);
        ksort($query);
        $canonicalQuery = implode('&', array_map(fn ($k, $v) => rawurlencode($k).'='.rawurlencode((string) $v), array_keys($query), $query));

        $request = implode("\n", [
            strtoupper($method),
            $parts['path'] ?? '/',
            $canonicalQuery,
            implode('', array_map(fn ($k, $v) => "{$k}:{$v}\n", array_keys($canonical), $canonical)),
            $signedHeaders,
            hash('sha256', $body),
        ]);

        $scope = "{$date}/{$region}/{$service}/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n".hash('sha256', $request);
        $key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service, hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4'.$secretKey, true), true), true), true);
        $headers['Authorization'] = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature=".hash_hmac('sha256', $toSign, $key);

        return $headers;
    }
}
