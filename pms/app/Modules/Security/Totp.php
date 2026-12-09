<?php

namespace App\Modules\Security;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Códigos de un solo uso por tiempo (TOTP, RFC 6238): los de Google
 * Authenticator, Microsoft Authenticator, 1Password, Authy… 6 cifras,
 * SHA-1 e intervalos de 30 segundos.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIOD = 30;

    /** Secreto nuevo: 20 bytes aleatorios en base32 (32 caracteres). */
    public static function secret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** Código de 6 cifras del intervalo dado (por defecto, el actual). */
    public static function code(string $secret, ?int $step = null): string
    {
        $step ??= self::step();
        $hash = hash_hmac('sha1', pack('N2', $step >> 32 & 0xFFFFFFFF, $step & 0xFFFFFFFF), self::unbase32($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Intervalo en el que vale el código (admite uno antes y uno después, por
     * desajustes de reloj), o null. Los intervalos <= $after no valen: así un
     * código ya usado no se puede repetir.
     */
    public static function verify(string $secret, string $code, ?int $after = null): ?int
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return null;
        }
        $now = self::step();
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (($after === null || $step > $after) && hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function step(): int
    {
        return intdiv(now()->getTimestamp(), self::PERIOD);
    }

    /** Dirección otpauth:// que leen las apps de autenticación. */
    public static function uri(string $secret, string $issuer, string $account): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account).'?'.http_build_query([
            'secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** QR en SVG para escanear con la app. */
    public static function qr(string $uri): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))->writeString($uri);

        return preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }

    private static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private static function unbase32(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $text))) as $c) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
