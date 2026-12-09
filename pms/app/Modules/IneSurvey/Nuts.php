<?php

namespace App\Modules\IneSurvey;

/**
 * Provincias e islas de España en códigos NUTS III, que es como la encuesta
 * del INE identifica la residencia de los viajeros residentes en España
 * (ID_PROVINCIA_ISLA). Baleares y Canarias van por isla.
 *
 * La provincia sale de las dos primeras cifras del código de municipio del
 * INE o, si no lo hay, del código postal (coinciden). La isla, del código postal.
 */
final class Nuts
{
    /** Código de provincia del INE → NUTS III (Baleares y Canarias, por isla aparte). */
    public const PROVINCES = [
        '01' => 'ES211', '02' => 'ES421', '03' => 'ES521', '04' => 'ES611', '05' => 'ES411', '06' => 'ES431',
        '08' => 'ES511', '09' => 'ES412', '10' => 'ES432', '11' => 'ES612', '12' => 'ES522', '13' => 'ES422',
        '14' => 'ES613', '15' => 'ES111', '16' => 'ES423', '17' => 'ES512', '18' => 'ES614', '19' => 'ES424',
        '20' => 'ES212', '21' => 'ES615', '22' => 'ES241', '23' => 'ES616', '24' => 'ES413', '25' => 'ES513',
        '26' => 'ES230', '27' => 'ES112', '28' => 'ES300', '29' => 'ES617', '30' => 'ES620', '31' => 'ES220',
        '32' => 'ES113', '33' => 'ES120', '34' => 'ES414', '36' => 'ES114', '37' => 'ES415', '39' => 'ES130',
        '40' => 'ES416', '41' => 'ES618', '42' => 'ES417', '43' => 'ES514', '44' => 'ES242', '45' => 'ES425',
        '46' => 'ES523', '47' => 'ES418', '48' => 'ES213', '49' => 'ES419', '50' => 'ES243', '51' => 'ES630',
        '52' => 'ES640',
    ];

    public const NAMES = [
        'ES111' => 'A Coruña', 'ES112' => 'Lugo', 'ES113' => 'Ourense', 'ES114' => 'Pontevedra', 'ES120' => 'Asturias',
        'ES130' => 'Cantabria', 'ES211' => 'Araba/Álava', 'ES212' => 'Gipuzkoa', 'ES213' => 'Bizkaia', 'ES220' => 'Navarra',
        'ES230' => 'La Rioja', 'ES241' => 'Huesca', 'ES242' => 'Teruel', 'ES243' => 'Zaragoza', 'ES300' => 'Madrid',
        'ES411' => 'Ávila', 'ES412' => 'Burgos', 'ES413' => 'León', 'ES414' => 'Palencia', 'ES415' => 'Salamanca',
        'ES416' => 'Segovia', 'ES417' => 'Soria', 'ES418' => 'Valladolid', 'ES419' => 'Zamora', 'ES421' => 'Albacete',
        'ES422' => 'Ciudad Real', 'ES423' => 'Cuenca', 'ES424' => 'Guadalajara', 'ES425' => 'Toledo', 'ES431' => 'Badajoz',
        'ES432' => 'Cáceres', 'ES511' => 'Barcelona', 'ES512' => 'Girona', 'ES513' => 'Lleida', 'ES514' => 'Tarragona',
        'ES521' => 'Alicante/Alacant', 'ES522' => 'Castellón/Castelló', 'ES523' => 'Valencia/València',
        'ES531' => 'Eivissa y Formentera', 'ES532' => 'Mallorca', 'ES533' => 'Menorca', 'ES611' => 'Almería',
        'ES612' => 'Cádiz', 'ES613' => 'Córdoba', 'ES614' => 'Granada', 'ES615' => 'Huelva', 'ES616' => 'Jaén',
        'ES617' => 'Málaga', 'ES618' => 'Sevilla', 'ES620' => 'Murcia', 'ES630' => 'Ceuta', 'ES640' => 'Melilla',
        'ES703' => 'El Hierro', 'ES704' => 'Fuerteventura', 'ES705' => 'Gran Canaria', 'ES706' => 'La Gomera',
        'ES707' => 'La Palma', 'ES708' => 'Lanzarote', 'ES709' => 'Tenerife',
    ];

    /** NUTS III a partir del código de municipio (5 cifras) o del código postal. Null si no se puede saber. */
    public static function fromAddress(?string $municipalityCode, ?string $postalCode): ?string
    {
        $postal = preg_match('/^\d{5}$/', (string) $postalCode) ? $postalCode : null;
        $muni = preg_match('/^\d{5}$/', (string) $municipalityCode) ? $municipalityCode : null;
        $province = substr($muni ?? $postal ?? '', 0, 2);

        return match ($province) {
            '' => null,
            '07' => self::balearic($postal),
            '35' => self::lasPalmas($postal),
            '38' => self::tenerife($postal),
            default => self::PROVINCES[$province] ?? null,
        };
    }

    /** Menorca 077xx, Eivissa 078xx y Formentera 0786x-0787x; el resto, Mallorca. */
    private static function balearic(?string $postal): string
    {
        $p = (int) $postal;

        return match (true) {
            $p >= 7700 && $p <= 7799 => 'ES533',
            $p >= 7800 && $p <= 7899 => 'ES531',
            default => 'ES532',
        };
    }

    /** Lanzarote 355xx, Fuerteventura 356xx; el resto, Gran Canaria. */
    private static function lasPalmas(?string $postal): string
    {
        $p = (int) $postal;

        return match (true) {
            $p >= 35500 && $p <= 35599 => 'ES708',
            $p >= 35600 && $p <= 35699 => 'ES704',
            default => 'ES705',
        };
    }

    /** La Palma 387xx, La Gomera 388xx, El Hierro 389xx; el resto, Tenerife. */
    private static function tenerife(?string $postal): string
    {
        $p = (int) $postal;

        return match (true) {
            $p >= 38700 && $p <= 38799 => 'ES707',
            $p >= 38800 && $p <= 38899 => 'ES706',
            $p >= 38900 && $p <= 38999 => 'ES703',
            default => 'ES709',
        };
    }
}
