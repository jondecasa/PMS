<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\IneSurvey\IneSurvey;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reports\Reports;
use App\Modules\Reservations\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Informes: ocupación, ADR y RevPAR; producción por canal; régimen (comidas por día); caja; facturación para la gestoría; tasa turística; encuesta del INE. */
class ReportsController extends Controller
{
    public const REPORTS = ['occupancy', 'channels', 'board', 'cash', 'invoicing', 'tourist-tax', 'ine'];

    public function __construct(private Reports $reports, private PropertyAccess $access, private IneSurvey $ine) {}

    public function index(Request $request): Response
    {
        [$report, $from, $to] = $this->params($request);

        return Inertia::render('Reports', [
            'report' => $report,
            'from' => $from,
            'to' => $to,
            'data' => $this->run($report, $this->access->scopeIds($request), $from, $to, $request),
            'methods' => array_map(fn ($l) => __($l), Payment::METHODS),
            'invoice_types' => array_map(fn ($l) => __($l), Invoice::TYPES),
        ]);
    }

    /** CSV para Excel en español: separador «;», coma decimal y BOM UTF-8. */
    public function export(Request $request, string $report): StreamedResponse
    {
        abort_unless(in_array($report, self::REPORTS, true), 404);
        $request->merge(['report' => $report]);
        [, $from, $to] = $this->params($request);
        $data = $this->run($report, $this->access->scopeIds($request), $from, $to, $request);
        [$head, $rows] = $this->table($report, $data);

        return response()->streamDownload(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $head, ';');
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_float($v) || (is_string($v) && preg_match('/^-?\d+\.\d+$/', $v)) ? str_replace('.', ',', (string) $v) : $v, $row), ';');
            }
            fclose($out);
        }, __('informe-:report-:from-:to.csv', ['report' => $report, 'from' => $from, 'to' => $to]), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function params(Request $request): array
    {
        $data = $request->validate([
            'report' => ['nullable', Rule::in(self::REPORTS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $report = $data['report'] ?? 'occupancy';
        $today = CarbonImmutable::today();
        // Por defecto: la caja de hoy, la facturación del mes pasado y el resto, el mes en curso.
        [$from, $to] = match ($report) {
            'cash' => [$today, $today],
            'board' => [$today, $today->addDays(13)], // las dos próximas semanas, para la cocina
            'invoicing', 'ine' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'tourist-tax' => [$today->startOfQuarter()->subQuarterNoOverflow(), $today->startOfQuarter()->subDay()], // trimestre pasado
            default => [$today->startOfMonth(), $today->endOfMonth()],
        };
        $from = $data['from'] ?? $from->toDateString();
        $to = $data['to'] ?? (isset($data['from']) ? $data['from'] : $to->toDateString());
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 731) {
            abort(422, __('El periodo no puede pasar de dos años.'));
        }

        return [$report, $from, $to];
    }

    private function run(string $report, array $ids, string $from, string $to, Request $request): array
    {
        return match ($report) {
            'occupancy' => $this->reports->occupancy($ids, $from, $to),
            'channels' => $this->reports->channels($ids, $from, $to),
            'board' => app(\App\Modules\Reports\BoardReport::class)->run($ids, $from, $to),
            'cash' => $this->reports->cash($ids, $from, $to),
            'invoicing' => $this->reports->invoices($ids, $from, $to),
            'tourist-tax' => $this->reports->touristTax($ids, $from, $to),
            'ine' => $this->ineData($request, $ids, $from),
        };
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function table(string $report, array $d): array
    {
        $channel = fn (string $c) => __(['direct' => 'Directa', 'web' => 'Web propia', 'booking' => 'Booking.com', 'airbnb' => 'Airbnb', 'expedia' => 'Expedia', 'other' => 'Otro canal'][$c] ?? $c);

        return match ($report) {
            'occupancy' => [
                [__('Periodo'), __('Noches disponibles'), __('Noches vendidas'), __('Ocupación %'), __('Ingresos alojamiento'), 'ADR', 'RevPAR'],
                array_map(fn ($r) => [$r['period'] ?? __('Total'), $r['available'], $r['sold'], (float) $r['occupancy'], $r['revenue'], $r['adr'], $r['revpar']], [...$d['rows'], $d['totals']]),
            ],
            'channels' => [
                [__('Canal'), __('Reservas'), __('Noches'), __('Ingresos alojamiento'), 'ADR', __('% de ingresos'), __('Cancelaciones')],
                [
                    ...array_map(fn ($r) => [$channel($r['channel']), $r['reservations'], $r['nights'], $r['revenue'], $r['adr'], (float) $r['share'], $r['cancelled']], $d['rows']),
                    [__('Total'), $d['totals']['reservations'], $d['totals']['nights'], $d['totals']['revenue'], $d['totals']['adr'], 100.0, $d['totals']['cancelled']],
                ],
            ],
            'board' => [
                [__('Fecha'), __('Huéspedes adultos'), __('Huéspedes niños'), __('Desayunos adultos'), __('Desayunos niños'), __('Comidas adultos'), __('Comidas niños'), __('Cenas adultos'), __('Cenas niños')],
                [
                    ...array_map(fn ($r) => [CarbonImmutable::parse($r['date'])->format('d/m/Y'), ...$r['guests'], ...$r['breakfast'], ...$r['lunch'], ...$r['dinner']], $d['rows']),
                    [__('Total'), ...$d['totals']['guests'], ...$d['totals']['breakfast'], ...$d['totals']['lunch'], ...$d['totals']['dinner']],
                ],
            ],
            'cash' => [
                [__('Fecha'), __('Hora'), __('Reserva'), __('Titular'), __('Alojamiento'), __('Forma de pago'), __('Importe'), __('Usuario'), __('Nota')],
                array_map(fn ($m) => [
                    CarbonImmutable::parse($m['at'])->setTimezone(config('app.timezone'))->format('d/m/Y'),
                    CarbonImmutable::parse($m['at'])->setTimezone(config('app.timezone'))->format('H:i'),
                    $m['code'], $m['holder'], $m['property'], __(Payment::METHODS[$m['method']] ?? $m['method']), $m['amount'], $m['user'], $m['note'],
                ], $d['movements']),
            ],
            'invoicing' => [
                [
                    __('Fecha'), __('Número'), __('Tipo'), __('Rectifica a'), __('Emisor'), __('NIF emisor'), __('Cliente'), __('NIF cliente'),
                    ...collect($d['rates'])->flatMap(fn ($r) => [__('Base :rate %', ['rate' => $r]), __('IVA :rate %', ['rate' => $r])])->all(),
                    __('Base imponible'), __('Cuota IVA'), __('No sujeto a IVA'), __('Total'), __('Estado'),
                ],
                array_map(fn ($r) => [
                    CarbonImmutable::parse($r['issue_date'])->format('d/m/Y'), $r['number'], $r['type'], $r['rectifies'], $r['entity'], $r['entity_tax_id'],
                    $r['customer'], $r['customer_tax_id'],
                    ...collect($d['rates'])->flatMap(fn ($rate) => [$r['by_rate'][$rate]['base'] ?? '0.00', $r['by_rate'][$rate]['vat'] ?? '0.00'])->all(),
                    $r['base'], $r['vat'], $r['not_subject'], $r['total'],
                    ['issued' => __('Emitida'), 'rectified' => __('Rectificada'), 'voided' => __('Anulada')][$r['status']] ?? $r['status'],
                ], $d['rows']),
            ],
            'tourist-tax' => [
                [__('Llegada'), __('Salida'), __('Reserva'), __('Titular'), __('Alojamiento'), __('Unidad'), __('Personas'), __('Exentas'), __('Noches gravadas'), __('Estancias'), __('Importe'), __('Facturada')],
                [
                    ...array_map(fn ($r) => [
                        CarbonImmutable::parse($r['arrival'])->format('d/m/Y'), CarbonImmutable::parse($r['departure'])->format('d/m/Y'),
                        $r['code'], $r['holder'], $r['property'], $r['unit'], $r['persons'], $r['exempt'], $r['taxable_nights'], $r['stays'], $r['amount'],
                        $r['invoiced'] ? __('Sí') : __('No'),
                    ], $d['rows']),
                    [__('Total'), '', '', '', '', '', $d['totals']['persons'], $d['totals']['exempt'], '', $d['totals']['stays'], $d['totals']['amount'], ''],
                ],
            ],
            'ine' => [
                [__('Residencia'), __('Código'), __('Viajeros'), __('Pernoctaciones')],
                $d['survey'] ? [
                    ...array_map(fn ($r) => [$r['label'], $r['code'], $r['entries'], $r['nights']], $d['survey']['residences']),
                    [__('Total'), '', $d['survey']['totals']['entries'], $d['survey']['totals']['nights']],
                ] : [],
            ],
        };
    }

    /**
     * Encuesta del INE: un alojamiento (el elegido, o el primero de los que ve) y un mes.
     *
     * @return array<string, mixed>
     */
    private function ineData(Request $request, array $ids, string $from): array
    {
        $properties = Property::whereIn('id', $ids)->orderBy('name')->get();
        $property = $properties->firstWhere('id', $request->query('property')) ?? $properties->first();
        $month = CarbonImmutable::parse($from);
        $open = $request->integer('open_days') ?: null;

        return [
            'properties' => $properties->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
            'property' => $property?->id,
            'survey' => $property ? $this->ine->build($property, $month->year, $month->month, $open) : null,
            'types' => IneSurvey::TYPES,
            'segments' => array_map(fn ($s) => __($s[0]), IneSurvey::SEGMENTS),
            'can_settings' => (bool) $request->user()?->can('settings'),
        ];
    }

    /** El fichero XML de la encuesta del INE, para subirlo en IRIA. */
    public function ineXml(Request $request, Property $property): \Illuminate\Http\Response
    {
        $this->access->assert($request->user(), $property->id);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'open_days' => ['nullable', 'integer', 'between:1,31']]);
        $month = CarbonImmutable::parse($data['month'].'-01');
        $survey = $this->ine->build($property, $month->year, $month->month, $data['open_days'] ?? null);
        abort_if($survey['issues'] !== [], 422, implode(' ', $survey['issues']));

        $name = sprintf('EOH_%s_%s.xml', preg_replace('/[^A-Za-z0-9]/', '', $survey['header']['registry']) ?: $property->booking_slug, $month->format('Y_m'));

        return response($this->ine->xml($survey), 200, [
            'Content-Type' => 'application/xml; charset=ISO-8859-1',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** Datos del establecimiento para la encuesta (cabecera y personal). */
    public function ineSettings(Request $request, Property $property): \Illuminate\Http\RedirectResponse
    {
        $this->access->assert($request->user(), $property->id);
        $types = IneSurvey::TYPES;
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys($types))],
            'category' => ['required', Rule::in($types[$request->input('type')] ?? [])],
            'registry' => ['nullable', 'string', 'max:50'],
            'address' => ['required', 'string', 'max:100'],
            'postal_code' => ['required', 'regex:/^\d{5}$/'],
            'municipality' => ['required', 'string', 'max:33'],
            'phone' => ['required', 'string', 'regex:/^\+?[\d\s.-]{9,20}$/'],
            'url' => ['nullable', 'url', 'max:100'],
            'beds' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'staff_unpaid' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'staff_fixed' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'staff_temporary' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);
        $data['registry'] ??= '';
        $property->forceFill(['address' => $data['address'], 'ine_survey' => array_diff_key($data, ['address' => 1])])->save();

        return back()->with('success', __('Datos para el INE guardados.'));
    }
}
