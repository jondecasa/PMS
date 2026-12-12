<?php

namespace App\Modules\Invoicing\TicketBai;

use InvalidArgumentException;

/**
 * Datos de cada hacienda foral: política de firma XAdES, servicios de envío
 * (producción y pruebas) y dirección del QR de cotejo.
 *
 * Araba y Gipuzkoa reciben el fichero TicketBAI tal cual. Bizkaia lo recibe
 * dentro del LROE (Batuz, modelo 240 para sociedades), comprimido con gzip.
 */
final class Territory
{
    public const ALL = ['araba', 'bizkaia', 'gipuzkoa'];

    public const LABELS = ['araba' => 'Araba / Álava', 'bizkaia' => 'Bizkaia', 'gipuzkoa' => 'Gipuzkoa'];

    private const DATA = [
        'araba' => [
            'policy' => 'https://ticketbai.araba.eus/tbai/sinadura/',
            'policy_digest' => '4Vk3uExj7tGn9DyUCPDsV9HRmK6KZfYdRiW3StOjcQA=',
            'produccion' => 'https://ticketbai.araba.eus/TicketBAI/v1',
            'pruebas' => 'https://pruebas-ticketbai.araba.eus/TicketBAI/v1',
            'alta' => '/facturas/',
            'anulacion' => '/anulaciones/',
            'subsanacion' => '/facturas/subsanarmodificar',
            'qr_produccion' => 'https://ticketbai.araba.eus/tbai/qrtbai/',
            'qr_pruebas' => 'https://pruebas-ticketbai.araba.eus/tbai/qrtbai/',
        ],
        'bizkaia' => [
            'policy' => 'https://www.batuz.eus/fitxategiak/batuz/ticketbai/sinadura_elektronikoaren_zehaztapenak_especificaciones_de_la_firma_electronica_v1_1.pdf',
            'policy_digest' => 'K2baIY0fk8jbkPHkffk5F5C46O5VuzDwH21dAovjVRs=',
            'produccion' => 'https://sarrerak.bizkaia.eus',
            'pruebas' => 'https://pruesarrerak.bizkaia.eus',
            'alta' => '/N3B4000M/aurkezpena',
            'anulacion' => '/N3B4000M/aurkezpena',
            'subsanacion' => null, // Bizkaia no tiene Zuzendu: se reenvía al LROE
            'qr_produccion' => 'https://batuz.eus/QRTBAI/',
            'qr_pruebas' => 'https://batuz.eus/QRTBAI/',
        ],
        'gipuzkoa' => [
            'policy' => 'https://www.gipuzkoa.eus/ticketbai/sinadura',
            'policy_digest' => '4LDJbY5hqHHHX858s9QV1P8yVGzo6H23P/iNRRv+PnQ=',
            'produccion' => 'https://tbai-z.egoitza.gipuzkoa.eus',
            'pruebas' => 'https://tbai-z.prep.gipuzkoa.eus',
            'alta' => '/sarrerak/alta',
            'anulacion' => '/sarrerak/baja',
            'subsanacion' => '/sarrerak/zuzendu-alta',
            'qr_produccion' => 'https://tbai.egoitza.gipuzkoa.eus/qr/',
            'qr_pruebas' => 'https://tbai.prep.gipuzkoa.eus/qr/',
        ],
    ];

    public static function check(?string $territory): string
    {
        if (! in_array($territory, self::ALL, true)) {
            throw new InvalidArgumentException("Territorio TicketBAI no válido: {$territory}");
        }

        return $territory;
    }

    /** @return array{0: string, 1: string} identificador de la política y su huella SHA-256 (base64) */
    public static function policy(string $territory): array
    {
        $d = self::DATA[self::check($territory)];

        return [$d['policy'], $d['policy_digest']];
    }

    /** Servicio de envío de altas, anulaciones o subsanaciones (Zuzendu) según el modo (pruebas / producción). */
    public static function endpoint(string $territory, string $kind): string
    {
        $d = self::DATA[self::check($territory)];
        $base = config('ticketbai.mode') === 'produccion' ? $d['produccion'] : $d['pruebas'];
        $path = $d[in_array($kind, ['anulacion', 'subsanacion'], true) ? $kind : 'alta'];
        if ($path === null) {
            throw new InvalidArgumentException("{$territory} no tiene servicio de {$kind}.");
        }

        return $base.$path;
    }

    /** Araba y Gipuzkoa corrigen un alta rechazada con el servicio Zuzendu; Bizkaia no. */
    public static function hasZuzendu(string $territory): bool
    {
        return self::DATA[self::check($territory)]['subsanacion'] !== null;
    }

    public static function qrBase(string $territory): string
    {
        $d = self::DATA[self::check($territory)];

        return config('ticketbai.mode') === 'produccion' ? $d['qr_produccion'] : $d['qr_pruebas'];
    }

    /** Provincia escrita a mano -> territorio, para proponerlo en la configuración. */
    public static function fromProvince(?string $province): ?string
    {
        $p = mb_strtolower(trim((string) $province));

        return match (true) {
            str_contains($p, 'araba'), str_contains($p, 'álava'), str_contains($p, 'alava') => 'araba',
            str_contains($p, 'bizkaia'), str_contains($p, 'vizcaya') => 'bizkaia',
            str_contains($p, 'gipuzkoa'), str_contains($p, 'guipúzcoa'), str_contains($p, 'guipuzcoa') => 'gipuzkoa',
            default => null,
        };
    }
}
