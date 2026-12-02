<?php

namespace App\Tenancy\Encryption;

/**
 * Envuelve y desenvuelve la clave de datos de un cliente con la clave maestra.
 * Local: clave maestra en el entorno. Producción: un KMS (la clave maestra
 * nunca sale del servicio de claves).
 */
interface KeyWrapper
{
    public function wrap(string $dataKey): string;

    public function unwrap(string $wrapped): string;
}
