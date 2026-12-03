<?php

namespace App\Support;

/** Idiomas de la aplicación. Los textos se escriben en español y lang/en.json los traduce. */
final class Locale
{
    public const SUPPORTED = ['es', 'en'];

    public const NAMES = ['es' => 'Español', 'en' => 'English'];

    public static function valid(?string $locale): ?string
    {
        return in_array($locale, self::SUPPORTED, true) ? $locale : null;
    }
}
