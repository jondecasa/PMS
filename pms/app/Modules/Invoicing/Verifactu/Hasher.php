<?php

namespace App\Modules\Invoicing\Verifactu;

/**
 * Huella de los registros de facturación (especificación técnica de la AEAT
 * para la generación de la huella, algoritmo 01 = SHA-256).
 *
 * La cadena se forma con "campo=valor" unidos por "&", con los valores sin
 * espacios al principio ni al final, y la huella del registro anterior de la
 * misma sociedad (vacía en el primero). Resultado en hexadecimal MAYÚSCULAS.
 * Verificado con los ejemplos oficiales (ver tests/Unit/VerifactuHasherTest).
 */
class Hasher
{
    public static function altaInput(string $issuerTaxId, string $number, string $issueDate, string $type, string $vatTotal, string $total, ?string $previousHash, string $generatedAt): string
    {
        return self::join([
            'IDEmisorFactura' => $issuerTaxId,
            'NumSerieFactura' => $number,
            'FechaExpedicionFactura' => $issueDate,
            'TipoFactura' => $type,
            'CuotaTotal' => $vatTotal,
            'ImporteTotal' => $total,
            'Huella' => $previousHash ?? '',
            'FechaHoraHusoGenRegistro' => $generatedAt,
        ]);
    }

    public static function anulacionInput(string $issuerTaxId, string $number, string $issueDate, ?string $previousHash, string $generatedAt): string
    {
        return self::join([
            'IDEmisorFacturaAnulada' => $issuerTaxId,
            'NumSerieFacturaAnulada' => $number,
            'FechaExpedicionFacturaAnulada' => $issueDate,
            'Huella' => $previousHash ?? '',
            'FechaHoraHusoGenRegistro' => $generatedAt,
        ]);
    }

    public static function hash(string $input): string
    {
        return strtoupper(hash('sha256', $input));
    }

    /** @param  array<string, string>  $fields */
    private static function join(array $fields): string
    {
        return implode('&', array_map(fn ($k, $v) => $k.'='.trim($v), array_keys($fields), $fields));
    }
}
