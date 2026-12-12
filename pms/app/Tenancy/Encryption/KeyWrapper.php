<?php

namespace App\Tenancy\Encryption;

/**
 * Envuelve y desenvuelve la clave de datos de un cliente con la clave maestra.
 * Local: clave maestra en el entorno. Producción: un KMS (la clave maestra
 * nunca sale del servicio de claves). El id del cliente liga la clave
 * envuelta a su dueño cuando el KMS lo admite (contexto de cifrado).
 */
interface KeyWrapper
{
    public function wrap(string $dataKey, string $tenantId): string;

    public function unwrap(string $wrapped, string $tenantId): string;
}
