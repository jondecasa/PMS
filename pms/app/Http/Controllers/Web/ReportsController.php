<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reports\Reports;
use App\Modules\Reservations\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Informes: ocupación, ADR y RevPAR; producción por canal; caja; facturación para la gestoría. */
class ReportsController extends Controller
{
    public const REPORTS = ['ocupacion', 'canales', 'caja', 'facturacion', 'tasa'];

    public function __construct(private Reports $reports, private PropertyAccess $access) {}

    public function index(Request $request): Response
    {
        [$report, $from, $to] = $this->params($request);

        return Inertia::render('Reports', [
            'report' => $report,
            'from' => $from,
            'to' => $to,
            'data' => $this->run($report, $this->access->scopeIds($request), $from, $to),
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
        $data = $this->run($report, $this->access->scopeIds($request), $from, $to);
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
        $report = $data['report'] ?? 'ocupacion';
        $today = CarbonImmutable::today();
        // Por defecto: la caja de hoy, la facturación del mes pasado y el resto, el mes en curso.
        [$from, $to] = match ($report) {
            'caja' => [$today, $today],
            'facturacion' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'tasa' => [$today->startOfQuarter()->subQuarterNoOverflow(), $today->startOfQuarter()->subDay()], // trimestre pasado
            default => [$today->startOfMonth(), $today->endOfMonth()],
        };
        $from = $data['from'] ?? $from->toDateString();
        $to = $data['to'] ?? (isset($data['from']) ? $data['from'] : $to->toDateString());
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 731) {
            abort(422, __('El periodo no puede pasar de dos años.'));
        }

        return [$report, $from, $to];
    }

    private function run(string $report, array $ids, string $from, string $to): array
    {
        return match ($report) {
            'ocupacion' => $this->reports->occupancy($ids, $from, $to),
            'canales' => $this->reports->channels($ids, $from, $to),
            'caja' => $this->reports->cash($ids, $from, $to),
            'facturacion' => $this->reports->invoices($ids, $from, $to),
            'tasa' => $this->reports->touristTax($ids, $from, $to),
        };
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function table(string $report, array $d): array
    {
        $channel = fn (string $c) => __(['direct' => 'Directa', 'web' => 'Web propia', 'booking' => 'Booking.com', 'airbnb' => 'Airbnb', 'expedia' => 'Expedia', 'other' => 'Otro canal'][$c] ?? $c);

        return match ($report) {
            'ocupacion' => [
                [__('Periodo'), __('Noches disponibles'), __('Noches vendidas'), __('Ocupación %'), __('Ingresos alojamiento'), 'ADR', 'RevPAR'],
                array_map(fn ($r) => [$r['period'] ?? __('Total'), $r['available'], $r['sold'], (float) $r['occupancy'], $r['revenue'], $r['adr'], $r['revpar']], [...$d['rows'], $d['totals']]),
            ],
            'canales' => [
                [__('Canal'), __('Reservas'), __('Noches'), __('Ingresos alojamiento'), 'ADR', __('% de ingresos'), __('Cancelaciones')],
                [
                    ...array_map(fn ($r) => [$channel($r['channel']), $r['reservations'], $r['nights'], $r['revenue'], $r['adr'], (float) $r['share'], $r['cancelled']], $d['rows']),
                    [__('Total'), $d['totals']['reservations'], $d['totals']['nights'], $d['totals']['revenue'], $d['totals']['adr'], 100.0, $d['totals']['cancelled']],
                ],
            ],
            'caja' => [
                [__('Fecha'), __('Hora'), __('Reserva'), __('Titular'), __('Alojamiento'), __('Forma de pago'), __('Importe'), __('Usuario'), __('Nota')],
                array_map(fn ($m) => [
                    CarbonImmutable::parse($m['at'])->setTimezone(config('app.timezone'))->format('d/m/Y'),
                    CarbonImmutable::parse($m['at'])->setTimezone(config('app.timezone'))->format('H:i'),
                    $m['code'], $m['holder'], $m['property'], __(Payment::METHODS[$m['method']] ?? $m['method']), $m['amount'], $m['user'], $m['note'],
                ], $d['movements']),
            ],
            'facturacion' => [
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
            'tasa' => [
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
        };
    }
}
