<?php

namespace App\Modules\Invoicing\TicketBai;

/**
 * CRC-8 de TicketBAI (polinomio x⁸+x²+x+1 = 0x07, valor inicial 0, sin
 * reflexión ni XOR final). Se usa en el identificador TBAI y en el QR,
 * escrito en decimal con tres cifras.
 */
final class Crc8
{
    public static function of(string $data): int
    {
        $crc = 0;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= ord($data[$i]);
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x80) ? (($crc << 1) ^ 0x07) & 0xFF : ($crc << 1) & 0xFF;
            }
        }

        return $crc;
    }

    /** Tres cifras decimales, como va en el identificador y en el QR. */
    public static function code(string $data): string
    {
        return str_pad((string) self::of($data), 3, '0', STR_PAD_LEFT);
    }
}
