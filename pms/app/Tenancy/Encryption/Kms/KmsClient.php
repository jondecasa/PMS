<?php

namespace App\Tenancy\Encryption\Kms;

/** Servicio de claves externo que cifra y descifra sin que la clave maestra salga de él. */
interface KmsClient
{
    /** Nombre corto del servicio, que va en el prefijo de la clave envuelta (aws, vault). */
    public function name(): string;

    public function encrypt(string $plaintext, string $tenantId): string;

    public function decrypt(string $ciphertext, string $tenantId): string;
}
