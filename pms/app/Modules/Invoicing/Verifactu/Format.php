<?php

namespace App\Modules\Invoicing\Verifactu;

use Carbon\CarbonInterface;

/** Formatos de Verifactu: fechas dd-mm-aaaa e importes con punto y dos decimales. */
class Format
{
    public static function date(CarbonInterface $d): string
    {
        return $d->format('d-m-Y');
    }

    public static function amount(string|float|int $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    /** FechaHoraHusoGenRegistro: ISO 8601 con huso horario, p. ej. 2026-12-05T10:15:30+01:00. */
    public static function timestamp(CarbonInterface $t): string
    {
        return $t->copy()->setTimezone(config('verifactu.timezone'))->format('Y-m-d\TH:i:sP');
    }
}
