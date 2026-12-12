<?php

namespace App\Modules\Invoicing\TicketBai;

use App\Modules\Invoicing\InvoicingError;
use App\Modules\Properties\Models\LegalEntity;
use OpenSSLAsymmetricKey;

/**
 * Certificado electrónico de una sociedad (PKCS#12, el .p12 / .pfx que da la
 * FNMT o Izenpe). Se guarda cifrado con la clave del cliente; aquí se abre solo
 * en memoria para firmar (TicketBAI) o para la conexión con la diputación o con
 * la AEAT (Verifactu).
 */
final class Certificate
{
    private function __construct(
        public readonly string $certPem,
        public readonly OpenSSLAsymmetricKey $key,
        /** @var array<int, string> certificados intermedios */
        public readonly array $chain = [],
    ) {}

    /** Abre un PKCS#12 (binario). Null si la contraseña no es correcta o el fichero no vale. */
    public static function fromPkcs12(string $p12, string $password): ?self
    {
        if (! openssl_pkcs12_read($p12, $out, $password)) {
            return null;
        }
        $key = openssl_pkey_get_private($out['pkey']);
        if (! $key || ! openssl_x509_check_private_key($out['cert'], $key)) {
            return null;
        }

        return new self($out['cert'], $key, array_values($out['extracerts'] ?? []));
    }

    public static function forEntity(LegalEntity $entity): self
    {
        if (! $entity->tbai_certificate) {
            throw new InvoicingError(__('La sociedad :name no tiene certificado electrónico. Súbelo en Configuración → Sociedades fiscales → Sistema fiscal.', ['name' => $entity->name]));
        }

        return self::fromPkcs12(base64_decode($entity->tbai_certificate), (string) $entity->tbai_certificate_password)
            ?? throw new InvoicingError(__('No se puede abrir el certificado de :name. Vuelve a subirlo.', ['name' => $entity->name]));
    }

    /**
     * Certificado de sello de entidad (persona jurídica, ETSI EN 319 411-2:
     * QCP-l y QCP-l-qscd). La AEAT los atiende en otra dirección (www10).
     */
    public function isSeal(): bool
    {
        $policies = (string) (openssl_x509_parse($this->certPem)['extensions']['certificatePolicies'] ?? '');

        return str_contains($policies, '0.4.0.194112.1.1') || str_contains($policies, '0.4.0.194112.1.3');
    }

    /** Certificado en DER y base64, como va en ds:X509Certificate. */
    public function base64Der(): string
    {
        return preg_replace('/-----[^-]+-----|\s+/', '', $this->certPem);
    }

    /** @return array{subject: string, tax_id: ?string, issuer: string, serial: string, valid_from: string, valid_to: string} */
    public function info(): array
    {
        $x = openssl_x509_parse($this->certPem);
        $subject = $x['subject'] ?? [];

        return [
            'subject' => (string) ($subject['CN'] ?? $subject['O'] ?? ''),
            'tax_id' => self::taxIdFrom($subject),
            'issuer' => (string) (($x['issuer']['CN'] ?? null) ?? ($x['issuer']['O'] ?? '')),
            'serial' => (string) $x['serialNumber'],
            'valid_from' => date('Y-m-d', $x['validFrom_time_t']),
            'valid_to' => date('Y-m-d', $x['validTo_time_t']),
        ];
    }

    /** Nombre del emisor en formato RFC 2253 (CN=...,O=...,C=ES), como pide ds:X509IssuerName. */
    public function issuerName(): string
    {
        $issuer = openssl_x509_parse($this->certPem, false)['issuer'] ?? [];
        $short = ['commonName' => 'CN', 'organizationName' => 'O', 'organizationalUnitName' => 'OU', 'countryName' => 'C',
            'localityName' => 'L', 'stateOrProvinceName' => 'ST', 'serialNumber' => 'SERIALNUMBER', 'emailAddress' => 'E'];
        $parts = [];
        foreach ($issuer as $k => $v) {
            foreach ((array) $v as $one) {
                $parts[] = ($short[$k] ?? $k).'='.addcslashes((string) $one, ',+"\\<>;=');
            }
        }

        return implode(',', array_reverse($parts));
    }

    public function serialNumber(): string
    {
        return (string) openssl_x509_parse($this->certPem)['serialNumber'];
    }

    /** Huella SHA-256 del certificado (DER), en base64, para xades:CertDigest. */
    public function digest(): string
    {
        return base64_encode(hash('sha256', base64_decode($this->base64Der()), true));
    }

    /** PEM con certificado y clave cifrada con $pass, para la conexión TLS con la diputación. */
    public function pemBundle(string $pass): string
    {
        openssl_pkey_export($this->key, $keyPem, $pass, ['config' => self::opensslConfig()]);

        return $this->certPem."\n".implode("\n", $this->chain)."\n".$keyPem;
    }

    /**
     * Certificado autofirmado para probar en modo simulado. Las diputaciones no
     * lo aceptan: en pruebas y producción hace falta uno real (FNMT, Izenpe...).
     *
     * @return array{p12: string, password: string}
     */
    public static function selfSigned(string $name, string $taxId): array
    {
        $cfg = ['config' => self::opensslConfig(), 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256', 'x509_extensions' => 'v3_firma'];
        $key = openssl_pkey_new($cfg);
        $csr = openssl_csr_new(['commonName' => mb_substr("{$name} - PRUEBAS", 0, 64), 'serialNumber' => "IDCES-{$taxId}", 'organizationName' => mb_substr($name, 0, 64), 'countryName' => 'ES'], $key, $cfg);
        $x509 = openssl_csr_sign($csr, null, $key, 730, $cfg, random_int(1, PHP_INT_MAX));
        $password = bin2hex(random_bytes(12));
        openssl_pkcs12_export($x509, $p12, $key, $password);

        return ['p12' => $p12, 'password' => $password];
    }

    private static function taxIdFrom(array $subject): ?string
    {
        foreach (['serialNumber', 'organizationIdentifier', '2.5.4.97'] as $k) {
            if (! empty($subject[$k]) && preg_match('/([A-Z0-9]{9})$/', (string) $subject[$k], $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /** openssl.cnf mínimo del proyecto: PHP en Windows no trae uno usable. */
    public static function opensslConfig(): string
    {
        return resource_path('ssl/openssl.cnf');
    }
}
