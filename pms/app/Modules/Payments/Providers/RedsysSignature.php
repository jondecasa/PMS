<?php

namespace App\Modules\Payments\Providers;

use InvalidArgumentException;

/**
 * Firma HMAC_SHA256_V1 de Redsys.
 *
 *  1. Se diversifica la clave del comercio cifrando el número de pedido con
 *     3DES (CBC, IV de ceros, relleno con ceros a múltiplo de 8).
 *  2. Firma = HMAC-SHA256(Ds_MerchantParameters en base64, clave diversificada),
 *     en base64.
 *
 * En las notificaciones Redsys usa base64 "URL safe" (- y _ en lugar de + y /):
 * se normaliza antes de comparar, y se compara en tiempo constante.
 */
class RedsysSignature
{
    public const VERSION = 'HMAC_SHA256_V1';

    public static function sign(string $merchantParamsB64, string $order, string $secretB64): string
    {
        $key = self::diversify($order, $secretB64);

        return base64_encode(hash_hmac('sha256', $merchantParamsB64, $key, true));
    }

    public static function verify(string $merchantParamsB64, string $receivedSignature, string $secretB64): bool
    {
        $params = self::decode($merchantParamsB64);
        $order = (string) ($params['Ds_Order'] ?? $params['DS_ORDER'] ?? '');
        if ($order === '') {
            return false;
        }
        // Como la librería oficial: se firma la cadena tal cual llega y se
        // compara en base64 URL-safe (así da igual cuál de los dos usó Redsys).
        $expected = self::sign($merchantParamsB64, $order, $secretB64);

        return hash_equals(self::urlSafe($expected), self::urlSafe($receivedSignature));
    }

    /** @return array<string, string> */
    public static function encodeParams(array $params): string
    {
        return base64_encode(json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed> */
    public static function decode(string $merchantParamsB64): array
    {
        $json = base64_decode(self::normalizeB64($merchantParamsB64), true);
        $data = $json === false ? null : json_decode($json, true);

        return is_array($data) ? array_map(fn ($v) => is_string($v) ? urldecode($v) : $v, $data) : [];
    }

    private static function diversify(string $order, string $secretB64): string
    {
        $secret = base64_decode($secretB64, true);
        if ($secret === false || $secret === '') {
            throw new InvalidArgumentException('Clave de Redsys no válida (debe ser la clave SHA-256 en base64).');
        }
        $len = (int) ceil(strlen($order) / 8) * 8;
        $data = str_pad($order, $len, "\0");

        return openssl_encrypt($data, 'des-ede3-cbc', $secret, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, "\0\0\0\0\0\0\0\0");
    }

    private static function normalizeB64(string $v): string
    {
        return strtr($v, '-_', '+/');
    }

    private static function urlSafe(string $v): string
    {
        return strtr($v, '+/', '-_');
    }
}
