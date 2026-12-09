<?php

namespace App\Modules\IneSurvey;

use App\Modules\Customers\Models\Customer;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\Countries;
use Carbon\CarbonImmutable;
use DOMDocument;

/**
 * Encuesta de Ocupación Hotelera del INE (mensual): el fichero XML que se sube
 * en IRIA (iria.ine.es), según el esquema SchemaHoteles.xsd de la Resolución
 * de 5 de octubre de 2007, más los datos complementarios (precios y personal).
 *
 * - Viajeros (ENTRADAS), SALIDAS y PERNOCTACIONES por día y lugar de
 *   residencia: país (ISO 3166-1 alfa-3) o, si residen en España, provincia o
 *   isla (NUTS III). Sale de los huéspedes registrados en el check-in; los que
 *   falten hasta completar adultos + niños toman la residencia del titular.
 * - Habitaciones ocupadas por día: dobles de uso doble o individual (unidades
 *   para dos personas) y otras; plazas supletorias, lo que pase de las plazas.
 * - Precios: ADR sin IVA por tipo de cliente (según el canal) y RevPAR.
 *
 * Cuenta las reservas confirmadas, en casa o terminadas, como el resto de informes.
 */
class IneSurvey
{
    /** Tipos y categorías que admite el INE (Tipo_Categoria.xml). */
    public const TYPES = [
        'Hoteles' => ['H1', 'H2', 'H3', 'H4', 'H5'],
        'Hoteles-apartamentos' => ['AP', 'HA', 'HA1', 'HA2', 'HA3', 'HA4', 'HA5'],
        'Hoteles-residencias' => ['HR', 'HR1', 'HR2', 'HR3', 'HR4', 'HR5'],
        'Moteles' => ['M1', 'M2', 'M3'],
        'Paradores Nacionales' => ['PN3', 'PN4', 'PN5'],
        'Ciudades de vacaciones' => ['CV1', 'CV2', 'CV3'],
        'Residencias-apartamentos' => ['RA1', 'RA2', 'RA3', 'RA4'],
        'Hostales' => ['HS', 'HS1', 'HS2', 'HS3', 'HSR', 'HSR1', 'HSR2', 'HSR3'],
        'Hostales generales' => ['HSE'],
        'Hostales especiales' => ['HSG'],
        'Casas de Huéspedes' => ['CH', 'CH1'],
        'Fondas' => ['F1', 'F2', 'F3'],
        'Pensiones' => ['P', 'P1', 'P2', 'P3', 'PA', 'PT'],
        'Otros' => ['Otras'],
    ];

    /** Tipos de cliente del apartado de precios, en el orden del esquema. */
    public const SEGMENTS = [
        'touroperador_tradicional' => ['Tour operador tradicional', 'ADR_TOUROPERADOR_TRADICIONAL', 'PCTN_HABITACIONES_OCUPADAS_TOUROPERADOR_TRADICIONAL'],
        'touroperador_online' => ['Tour operador on-line', 'ADR_TOUROPERADOR_ONLINE', 'PCTN_HABITACIONES_OCUPADAS_TOUROPERADOR_ONLINE'],
        'empresas' => ['Empresas', 'ADR_EMPRESAS', 'PCTN_HABITACIONES_OCUPADAS_EMPRESAS'],
        'agencia_tradicional' => ['Agencia de viajes tradicional', 'ADR_AGENCIA_DE_VIAJE_TRADICIONAL', 'PCTN_HABITACIONES_OCUPADAS_AGENCIA_TRADICIONAL'],
        'agencia_online' => ['Agencia de viajes on-line', 'ADR_AGENCIA_DE_VIAJE_ONLINE', 'PCTN_HABITACIONES_OCUPADAS_AGENCIA_ONLINE'],
        'particulares' => ['Particulares', 'ADR_PARTICULARES', 'PCTN_HABITACIONES_OCUPADAS_PARTICULARES'],
        'grupos' => ['Grupos', 'ADR_GRUPOS', 'PCTN_HABITACIONES_OCUPADAS_GRUPOS'],
        'internet' => ['Contratación directa en la web', 'ADR_INTERNET', 'PCTN_HABITACIONES_OCUPADAS_INTERNET'],
        'otros' => ['Otros', 'ADR_OTROS', 'PCTN_HABITACIONES_OCUPADAS_OTROS'],
    ];

    /** Canal de la reserva → tipo de cliente (las de grupo van a «Grupos»). */
    private const CHANNEL_SEGMENT = [
        'direct' => 'particulares', 'web' => 'internet',
        'booking' => 'agencia_online', 'expedia' => 'agencia_online', 'airbnb' => 'agencia_online',
    ];

    /** IVA del alojamiento: el ADR del INE va sin IVA. */
    private const VAT = 10;

    /** Datos de la cabecera que no pueden faltar. */
    public const MISSING = [
        'company' => 'la razón social (sociedad del alojamiento)',
        'address' => 'la dirección',
        'municipality' => 'el municipio',
        'province' => 'la provincia',
        'phone' => 'el teléfono',
        'category' => 'la categoría',
    ];

    private const SOLD = [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT];

    public const DEFAULTS = [
        'type' => null, 'category' => null, 'registry' => '', 'postal_code' => null, 'municipality' => null,
        'phone' => null, 'url' => null, 'beds' => null,
        'staff_unpaid' => null, 'staff_fixed' => null, 'staff_temporary' => null,
    ];

    /** Datos del establecimiento para la encuesta, con lo que se puede deducir del alojamiento. */
    public static function settings(Property $p): array
    {
        $s = array_merge(self::DEFAULTS, array_intersect_key($p->ine_survey ?? [], self::DEFAULTS));
        $entity = $p->legal_entity_id ? LegalEntity::find($p->legal_entity_id) : null;
        $s['type'] ??= match ($p->type) {
            'hotel' => 'Hoteles',
            'hostal' => 'Hostales',
            default => 'Otros',
        };
        $s['category'] ??= $s['type'] === 'Otros' ? 'Otras' : null;
        $s['postal_code'] ??= $entity?->postal_code;
        $s['municipality'] ??= $p->city ?: $entity?->city;
        $s['address'] = $p->address ?: $entity?->address;

        return $s;
    }

    /**
     * Toda la encuesta de un alojamiento y mes, con los avisos que impiden enviarla.
     *
     * @return array<string, mixed>
     */
    public function build(Property $property, int $year, int $month, ?int $openDays = null): array
    {
        $first = CarbonImmutable::create($year, $month, 1);
        $days = $first->daysInMonth;
        $openDays = max(1, min($days, $openDays ?? $days));
        $s = self::settings($property);
        $entity = $property->legal_entity_id ? LegalEntity::find($property->legal_entity_id) : null;
        $units = Unit::where('property_id', $property->id)->with('unitType:id,capacity')->get(['id', 'unit_type_id']);
        $beds = (int) ($s['beds'] ?: $units->sum(fn ($u) => (int) ($u->unitType?->capacity ?? 0)));
        $ownNuts = Nuts::fromAddress(null, $s['postal_code']);

        $from = $first->toDateString();
        $end = $first->addMonth()->toDateString(); // primer día del mes siguiente
        $reservations = Reservation::where('property_id', $property->id)->whereIn('status', self::SOLD)
            ->whereDate('arrival', '<=', $end)->whereDate('departure', '>=', $from)
            ->with(['guests' => fn ($q) => $q->orderByDesc('is_holder')->orderBy('created_at'), 'unit.unitType:id,capacity'])
            ->get();
        $customerCountry = Customer::whereIn('id', $reservations->pluck('customer_id')->filter()->unique())->pluck('country', 'id');

        $res = [];       // residencia => [día => [e, s, p]]
        $rooms = [];     // día => [dd, di, other]
        $segments = array_fill_keys(array_keys(self::SEGMENTS), ['nights' => 0, 'revenue' => 0.0]);
        $unknown = 0;
        $pendingArrivals = 0;
        $today = CarbonImmutable::today()->toDateString();

        foreach ($reservations as $r) {
            $arrival = CarbonImmutable::parse($r->arrival);
            $departure = CarbonImmutable::parse($r->departure);
            if ($r->status === Reservation::CONFIRMED && $r->arrival->toDateString() < $today && $arrival->month === $month) {
                $pendingArrivals++;
            }
            $persons = max(1, (int) $r->adults + (int) $r->children);
            $keys = [];
            foreach ($r->guests->take($persons) as $g) {
                $keys[] = $this->residence($g->country ?: $g->nationality, $g->municipality_code, $g->postal_code);
            }
            $fallback = $keys[0] ?? $this->residence($customerCountry[$r->customer_id] ?? null, null, null);
            while (count($keys) < $persons) {
                $keys[] = $fallback;
            }
            foreach ($keys as $i => $k) {
                if ($k === null) {
                    $unknown++;
                    $keys[$i] = $ownNuts;
                }
            }

            foreach (array_filter($keys) as $k) {
                if ($arrival->toDateString() >= $from && $arrival->toDateString() < $end) {
                    $res[$k][$arrival->day][0] = ($res[$k][$arrival->day][0] ?? 0) + 1;
                }
                if ($departure->toDateString() >= $from && $departure->toDateString() < $end) {
                    $res[$k][$departure->day][1] = ($res[$k][$departure->day][1] ?? 0) + 1;
                }
            }

            $nights = max(1, $r->nights());
            $nightly = collect($r->nightly ?? [])->pluck('price', 'date');
            $flat = (float) $r->total / $nights;
            $double = (int) ($r->unit?->unitType?->capacity ?? 0) === 2;
            $segment = $r->group_id ? 'grupos' : (self::CHANNEL_SEGMENT[$r->channel] ?? 'otros');
            for ($d = $arrival; $d->lt($departure); $d = $d->addDay()) {
                if ($d->toDateString() < $from || $d->toDateString() >= $end) {
                    continue;
                }
                foreach (array_filter($keys) as $k) {
                    $res[$k][$d->day][2] = ($res[$k][$d->day][2] ?? 0) + 1;
                }
                $slot = $double ? ($persons >= 2 ? 0 : 1) : 2;
                $rooms[$d->day] ??= [0, 0, 0];
                $rooms[$d->day][$slot]++;
                $price = $nightly->isNotEmpty() ? (float) ($nightly[$d->toDateString()] ?? $flat) : $flat;
                if ($price > 0) { // las noches de cortesía no entran en los precios
                    $segments[$segment]['nights']++;
                    $segments[$segment]['revenue'] += $price / (1 + self::VAT / 100);
                }
            }
        }

        // Residencias: países primero (por código) y luego provincias, con los días con movimiento.
        ksort($res);
        $residences = [];
        $activeDays = [];
        foreach ($res as $key => $byDay) {
            ksort($byDay);
            $rows = [];
            foreach ($byDay as $day => $v) {
                $row = ['day' => $day, 'entries' => $v[0] ?? 0, 'exits' => $v[1] ?? 0, 'nights' => $v[2] ?? 0];
                if ($row['entries'] || $row['exits'] || $row['nights']) {
                    $rows[] = $row;
                    $activeDays[$day] = true;
                }
            }
            if ($rows) {
                $isProvince = str_starts_with($key, 'ES') && strlen($key) === 5;
                $residences[] = [
                    'code' => $key, 'kind' => $isProvince ? 'province' : 'country',
                    'label' => $isProvince ? Nuts::NAMES[$key] : $key,
                    'days' => $rows,
                    'entries' => array_sum(array_column($rows, 'entries')),
                    'nights' => array_sum(array_column($rows, 'nights')),
                ];
            }
        }
        usort($residences, fn ($a, $b) => [$a['kind'] === 'country', $a['label']] <=> [$b['kind'] === 'country', $b['label']]);

        $occupied = []; // día => personas
        foreach ($residences as $r) {
            foreach ($r['days'] as $d) {
                $occupied[$d['day']] = ($occupied[$d['day']] ?? 0) + $d['nights'];
            }
        }
        ksort($rooms);
        $roomRows = [];
        foreach ($rooms as $day => [$dd, $di, $other]) {
            $roomRows[] = ['day' => $day, 'extra_beds' => max(0, ($occupied[$day] ?? 0) - $beds), 'double_double' => $dd, 'double_single' => $di, 'other' => $other];
            $activeDays[$day] = true;
        }

        $sold = array_sum(array_column($segments, 'nights'));
        $revenue = array_sum(array_column($segments, 'revenue'));
        $prices = [
            'adr' => $this->money($sold ? $revenue / $sold : 0),
            'revpar' => $this->money($units->count() ? $revenue / ($units->count() * $openDays) : 0),
            'segments' => $this->shares($segments),
        ];

        $staff = [$s['staff_unpaid'], $s['staff_fixed'], $s['staff_temporary']];
        $data = [
            'property_id' => $property->id,
            'month' => $first->format('Y-m'),
            'days' => $days,
            'open_days' => $openDays,
            'header' => [
                'company' => $entity?->name, 'name' => $property->name, 'tax_id' => $this->taxId($entity?->tax_id),
                'registry' => (string) $s['registry'], 'address' => $property->address ?: $entity?->address,
                'postal_code' => $s['postal_code'], 'locality' => $property->city, 'municipality' => $s['municipality'],
                'province' => $property->province ?: ($ownNuts ? Nuts::NAMES[$ownNuts] : null),
                'phone' => $s['phone'] ? preg_replace('/[^\d+]/', '', $s['phone']) : null,
                'type' => $s['type'], 'category' => $s['category'], 'rooms' => $units->count(), 'beds' => $beds, 'url' => $s['url'],
            ],
            'residences' => $residences,
            'rooms' => $roomRows,
            'prices' => $prices,
            'staff' => in_array(null, $staff, true) && array_filter($staff, fn ($v) => $v !== null) === [] ? null
                : ['unpaid' => (int) $staff[0], 'fixed' => (int) $staff[1], 'temporary' => (int) $staff[2]],
            'totals' => [
                'entries' => array_sum(array_column($residences, 'entries')),
                'nights' => array_sum(array_column($residences, 'nights')),
                'rooms' => array_sum(array_map(fn ($r) => $r['double_double'] + $r['double_single'] + $r['other'], $roomRows)),
                'unknown' => $unknown,
                'pending_arrivals' => $pendingArrivals,
            ],
            'settings' => $s,
        ];
        $data['issues'] = $this->issues($data, count($activeDays), $ownNuts);
        if ($data['issues'] === []) {
            $data['issues'] = $this->schemaErrors($this->xml($data));
        }

        return $data;
    }

    /** El fichero XML para IRIA (ISO-8859-1, como el esquema). */
    public function xml(array $d): string
    {
        $doc = new DOMDocument('1.0', 'ISO-8859-1');
        $doc->formatOutput = true;
        $add = function ($parent, string $name, mixed $value = null) use ($doc) {
            $el = $doc->createElement($name);
            if ($value !== null) {
                $el->appendChild($doc->createTextNode((string) $value));
            }

            return $parent->appendChild($el);
        };
        $h = $d['header'];
        $root = $doc->appendChild($doc->createElement('ENCUESTA'));

        $c = $add($root, 'CABECERA');
        $date = $add($c, 'FECHA_REFERENCIA');
        $add($date, 'MES', substr($d['month'], 5, 2));
        $add($date, 'ANYO', substr($d['month'], 0, 4));
        $add($c, 'DIAS_ABIERTO_MES_REFERENCIA', sprintf('%02d', $d['open_days']));
        $add($c, 'RAZON_SOCIAL', mb_substr((string) $h['company'], 0, 100));
        $add($c, 'NOMBRE_ESTABLECIMIENTO', mb_substr((string) $h['name'], 0, 100));
        $add($c, 'CIF_NIF', $h['tax_id']);
        $add($c, 'NUMERO_REGISTRO', mb_substr($h['registry'], 0, 50));
        $add($c, 'DIRECCION', mb_substr((string) $h['address'], 0, 100));
        $add($c, 'CODIGO_POSTAL', $h['postal_code']);
        if ($h['locality']) {
            $add($c, 'LOCALIDAD', mb_substr($h['locality'], 0, 100));
        }
        $add($c, 'MUNICIPIO', mb_substr((string) $h['municipality'], 0, 33));
        $add($c, 'PROVINCIA', mb_substr((string) $h['province'], 0, 25));
        $add($c, 'TELEFONO_1', $h['phone']);
        $add($c, 'TIPO', $h['type']);
        $add($c, 'CATEGORIA', $h['category']);
        $add($c, 'HABITACIONES', $h['rooms']);
        $add($c, 'PLAZAS_DISPONIBLES_SIN_SUPLETORIAS', $h['beds']);
        if ($h['url']) {
            $add($c, 'URL', mb_substr($h['url'], 0, 100));
        }

        // El esquema pide al menos una residencia y un día de habitaciones: un mes sin
        // viajeros va como la provincia del establecimiento, con el día 1 a cero.
        $residences = $d['residences'] ?: [['code' => Nuts::fromAddress(null, $h['postal_code']) ?? 'ES300', 'kind' => 'province', 'days' => [['day' => 1, 'entries' => 0, 'exits' => 0, 'nights' => 0]]]];
        $a = $add($root, 'ALOJAMIENTO');
        foreach ($residences as $r) {
            $el = $add($a, 'RESIDENCIA');
            $add($el, $r['kind'] === 'province' ? 'ID_PROVINCIA_ISLA' : 'ID_PAIS', $r['code']);
            foreach ($r['days'] as $day) {
                $m = $add($el, 'MOVIMIENTO');
                $add($m, 'N_DIA', sprintf('%02d', $day['day']));
                $add($m, 'ENTRADAS', $day['entries']);
                $add($m, 'SALIDAS', $day['exits']);
                $add($m, 'PERNOCTACIONES', $day['nights']);
            }
        }

        $hab = $add($root, 'HABITACIONES');
        foreach ($d['rooms'] ?: [['day' => 1, 'extra_beds' => 0, 'double_double' => 0, 'double_single' => 0, 'other' => 0]] as $day) {
            $m = $add($hab, 'HABITACIONES_MOVIMIENTO');
            $add($m, 'HABITACIONES_N_DIA', sprintf('%02d', $day['day']));
            $add($m, 'PLAZAS_SUPLETORIAS', $day['extra_beds']);
            $add($m, 'HABITACIONES_DOBLES_USO_DOBLE', $day['double_double']);
            $add($m, 'HABITACIONES_DOBLES_USO_INDIVIDUAL', $day['double_single']);
            $add($m, 'HABITACIONES_OTRAS', $day['other']);
        }

        $p = $add($root, 'PRECIOS');
        $add($p, 'REVPAR_MENSUAL', $d['prices']['revpar']);
        $add($p, 'ADR_MENSUAL', $d['prices']['adr']);
        foreach (self::SEGMENTS as $key => [, $adr, $pct]) {
            $add($p, $adr, $d['prices']['segments'][$key]['adr']);
            $add($p, $pct, $d['prices']['segments'][$key]['pct']);
        }

        if ($d['staff']) {
            $st = $add($root, 'PERSONAL_OCUPADO');
            $add($st, 'PERSONAL_NO_REMUNERADO', $d['staff']['unpaid']);
            $add($st, 'PERSONAL_REMUNERADO_FIJO', $d['staff']['fixed']);
            $add($st, 'PERSONAL_REMUNERADO_EVENTUAL', $d['staff']['temporary']);
        }

        return $doc->saveXML();
    }

    /** Errores del XML frente al esquema oficial (vacío si es válido). */
    public function schemaErrors(string $xml): array
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $doc->schemaValidate(resource_path('xsd/ine/SchemaHoteles.xsd'));
        $errors = array_map(fn ($e) => __('El fichero no cumple el esquema del INE: :error', ['error' => trim($e->message)]), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return array_values(array_unique($errors));
    }

    /** País (ISO alfa-3) o, si reside en España, su provincia o isla (NUTS III). */
    private function residence(?string $country, ?string $municipality, ?string $postal): ?string
    {
        $country = $country ? strtoupper($country) : null;
        if ($country === 'ES') {
            return Nuts::fromAddress($municipality, $postal);
        }

        return Countries::alpha3($country);
    }

    /** ADR y % de habitaciones por tipo de cliente; los % suman 100 (si hay ventas). */
    private function shares(array $segments): array
    {
        $total = array_sum(array_column($segments, 'nights'));
        $out = [];
        foreach ($segments as $k => $s) {
            $pct = $total ? round($s['nights'] / $total * 100, 2) : 0.0;
            if ($s['nights'] && $pct < 0.01) {
                $pct = 0.01; // el INE no admite ADR con un 0 % de habitaciones
            }
            $out[$k] = ['nights' => $s['nights'], 'adr' => $this->money($s['nights'] ? $s['revenue'] / $s['nights'] : 0), 'pct' => $pct];
        }
        if ($total) {
            $big = array_search(max(array_column($out, 'nights')), array_column($out, 'nights', null), true);
            $big = array_keys($out)[$big];
            $out[$big]['pct'] = round($out[$big]['pct'] + 100 - array_sum(array_column($out, 'pct')), 2);
        }

        return array_map(fn ($s) => [...$s, 'pct' => number_format($s['pct'], 2, '.', '')], $out);
    }

    private function issues(array $d, int $activeDays, ?string $ownNuts): array
    {
        $h = $d['header'];
        $out = [];
        foreach (self::MISSING as $field => $label) {
            if (! $h[$field]) {
                $out[] = __('Falta :what.', ['what' => __($label)]);
            }
        }
        if (! preg_match('/^\d{5}$/', (string) $h['postal_code']) || ! $ownNuts) {
            $out[] = __('Falta un código postal español válido del establecimiento.');
        }
        if (! $h['tax_id']) {
            $out[] = __('El NIF de la sociedad no es válido para el INE (9 caracteres).');
        }
        if ($h['phone'] && (strlen($h['phone']) < 9 || strlen($h['phone']) > 13)) {
            $out[] = __('El teléfono debe tener entre 9 y 13 cifras.');
        }
        if ($h['category'] && ! in_array($h['category'], self::TYPES[$h['type']] ?? [], true)) {
            $out[] = __('La categoría :category no corresponde al tipo :type.', ['category' => $h['category'], 'type' => $h['type']]);
        }
        if ($h['rooms'] < 1 || $h['beds'] < 1) {
            $out[] = __('El alojamiento no tiene unidades o plazas.');
        }
        if ($activeDays > $d['open_days']) {
            $out[] = __('Hay movimiento en :n días, más que los días abierto (:open).', ['n' => $activeDays, 'open' => $d['open_days']]);
        }

        return $out;
    }

    /** NIF en el formato del INE: 9 caracteres, sin prefijo de país. */
    private function taxId(?string $nif): ?string
    {
        $n = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $nif));
        if (strlen($n) === 11 && str_starts_with($n, 'ES')) {
            $n = substr($n, 2);
        }

        return preg_match('/^[A-Z0-9]\d{7}[A-Z0-9]$/', $n) ? $n : null;
    }

    private function money(float $n): string
    {
        return number_format(min(9999.99, round($n, 2)), 2, '.', '');
    }
}
