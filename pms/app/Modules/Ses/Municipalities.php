<?php

namespace App\Modules\Ses;

/**
 * Municipios del INE (código de 5 cifras: 2 de la provincia y 3 del
 * municipio), que SES.Hospedajes pide en los domicilios en España.
 *
 * La lista está en public/data/ine-municipios.json: el navegador la descarga
 * una vez para el buscador y el servidor la usa para validar los códigos.
 * Se regenera con la relación de municipios que publica el INE cada año.
 */
class Municipalities
{
    /** @var array<string, string>|null código => nombre */
    private static ?array $byCode = null;

    /** @var array<string, string> */
    private static array $provinces = [];

    public static function path(): string
    {
        return public_path('data/ine-municipios.json');
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::all()[$code]);
    }

    /** "Madrid (Madrid)", o null si el código no existe. */
    public static function label(?string $code): ?string
    {
        $name = $code ? (self::all()[$code] ?? null) : null;

        return $name ? $name.' ('.(self::$provinces[substr($code, 0, 2)] ?? '').')' : null;
    }

    /** @return array<string, string> */
    private static function all(): array
    {
        if (self::$byCode === null) {
            $data = json_decode((string) file_get_contents(self::path()), true);
            self::$provinces = $data['provinces'] ?? [];
            self::$byCode = [];
            foreach ($data['municipalities'] ?? [] as [$code, $name]) {
                self::$byCode[$code] = $name;
            }
        }

        return self::$byCode;
    }
}
