<?php

namespace App\Support;

/** Importes para mostrar, en el formato del idioma actual: 1.234,50 € (es) o €1,234.50 (en). */
final class Money
{
    public static function format(float|int|string|null $amount): string
    {
        $n = (float) $amount;

        return app()->getLocale() === 'en'
            ? '€'.number_format($n, 2, '.', ',')
            : number_format($n, 2, ',', '.').' €';
    }
}
