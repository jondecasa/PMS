<?php

namespace App\Modules\Reports;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Informes de gestión. Todos reciben los alojamientos (los que ve el usuario)
 * y un rango de fechas [from, to], ambos incluidos.
 *
 * - Ocupación, ADR y RevPAR: por noches. Una noche vendida es una noche de una
 *   reserva confirmada, en casa o terminada. El ingreso de cada noche es el
 *   que se guardó al reservar (o el total entre las noches). Solo alojamiento,
 *   IVA incluido, sin extras.
 * - Producción por canal: lo mismo, agrupado por canal.
 * - Caja: cobros y devoluciones por día y forma de pago.
 * - Facturación: facturas emitidas, con el desglose de IVA, para la gestoría.
 */
class Reports
{
    /** Reservas que cuentan como vendidas. */
    private const SOLD = [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT];

    /**
     * @param  array<int, string>  $propertyIds
     * @return array{rows: array<int, array<string, mixed>>, totals: array<string, mixed>, group: string}
     */
    public function occupancy(array $propertyIds, string $from, string $to): array
    {
        $group = CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 62 ? 'month' : 'day';
        $units = Unit::whereIn('property_id', $propertyIds)->count();
        $nights = $this->soldNights($propertyIds, $from, $to);

        $buckets = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $key = $group === 'month' ? $d->format('Y-m') : $d->toDateString();
            $buckets[$key] ??= ['period' => $key, 'available' => 0, 'sold' => 0, 'revenue' => 0.0];
            $buckets[$key]['available'] += $units;
        }
        foreach ($nights as $n) {
            $key = $group === 'month' ? substr($n['date'], 0, 7) : $n['date'];
            $buckets[$key]['sold']++;
            $buckets[$key]['revenue'] += $n['price'];
        }

        $rows = array_map(fn ($b) => $this->kpis($b), array_values($buckets));
        $totals = $this->kpis([
            'period' => null,
            'available' => array_sum(array_column($buckets, 'available')),
            'sold' => array_sum(array_column($buckets, 'sold')),
            'revenue' => array_sum(array_column($buckets, 'revenue')),
        ]);

        return ['rows' => $rows, 'totals' => $totals, 'group' => $group];
    }

    /** @return array{rows: array<int, array<string, mixed>>, totals: array<string, mixed>} */
    public function channels(array $propertyIds, string $from, string $to): array
    {
        $by = [];
        foreach ($this->soldNights($propertyIds, $from, $to) as $n) {
            $c = $n['channel'];
            $by[$c] ??= ['channel' => $c, 'reservations' => [], 'nights' => 0, 'revenue' => 0.0];
            $by[$c]['reservations'][$n['reservation_id']] = true;
            $by[$c]['nights']++;
            $by[$c]['revenue'] += $n['price'];
        }
        // Cancelaciones de estancias que tocaban el periodo (no suman ingresos).
        $cancelled = Reservation::whereIn('property_id', $propertyIds)->whereIn('status', [Reservation::CANCELLED, Reservation::NO_SHOW])
            ->whereDate('arrival', '<=', $to)->whereDate('departure', '>', $from)
            ->selectRaw('channel, count(*) as n')->groupBy('channel')->pluck('n', 'channel');

        $total = array_sum(array_column($by, 'revenue'));
        $rows = [];
        foreach (array_unique([...array_keys($by), ...$cancelled->keys()->all()]) as $c) {
            $b = $by[$c] ?? ['channel' => $c, 'reservations' => [], 'nights' => 0, 'revenue' => 0.0];
            $rows[] = [
                'channel' => $c,
                'reservations' => count($b['reservations']),
                'nights' => $b['nights'],
                'revenue' => $this->money($b['revenue']),
                'adr' => $this->money($b['nights'] ? $b['revenue'] / $b['nights'] : 0),
                'share' => $total > 0 ? round($b['revenue'] / $total * 100, 1) : 0.0,
                'cancelled' => (int) ($cancelled[$c] ?? 0),
            ];
        }
        usort($rows, fn ($a, $b) => (float) $b['revenue'] <=> (float) $a['revenue']);
        $nightsTotal = array_sum(array_column($rows, 'nights'));

        return ['rows' => $rows, 'totals' => [
            'reservations' => array_sum(array_column($rows, 'reservations')),
            'nights' => $nightsTotal,
            'revenue' => $this->money($total),
            'adr' => $this->money($nightsTotal ? $total / $nightsTotal : 0),
            'cancelled' => array_sum(array_column($rows, 'cancelled')),
        ]];
    }

    /**
     * Cobros del periodo (por la hora local del alojamiento, la de la app).
     *
     * @return array{movements: array<int, array<string, mixed>>, by_method: array<string, string>, by_day: array<int, array<string, mixed>>, total: string}
     */
    public function cash(array $propertyIds, string $from, string $to): array
    {
        $tz = config('app.timezone');
        $payments = Payment::with('reservation:id,code,holder_name,property_id', 'reservation.property:id,name', 'user:id,name', 'invoice:id,number,customer_name', 'property:id,name')
            ->whereIn('property_id', $propertyIds)
            ->where('paid_at', '>=', CarbonImmutable::parse($from, $tz)->startOfDay())
            ->where('paid_at', '<', CarbonImmutable::parse($to, $tz)->addDay()->startOfDay())
            ->orderBy('paid_at')->get();

        $byMethod = [];
        $byDay = [];
        foreach ($payments as $p) {
            $byMethod[$p->method] = bcadd($byMethod[$p->method] ?? '0', (string) $p->amount, 2);
            $day = $p->paid_at->copy()->setTimezone($tz)->toDateString();
            $byDay[$day] ??= ['date' => $day, 'total' => '0.00', 'methods' => []];
            $byDay[$day]['total'] = bcadd($byDay[$day]['total'], (string) $p->amount, 2);
            $byDay[$day]['methods'][$p->method] = bcadd($byDay[$day]['methods'][$p->method] ?? '0', (string) $p->amount, 2);
        }

        return [
            'movements' => $payments->map(fn (Payment $p) => [
                'id' => $p->id,
                'at' => $p->paid_at->toIso8601String(),
                'reservation_id' => $p->reservation_id,
                'code' => $p->reservation?->code ?? $p->invoice?->number,
                'holder' => $p->reservation?->holder_name ?? ($p->invoice ? __('Venta TPV').($p->invoice->customer_name ? ' · '.$p->invoice->customer_name : '') : null),
                'property' => $p->reservation?->property?->name ?? $p->property?->name,
                'invoice_id' => $p->invoice_id,
                'method' => $p->method,
                'amount' => (string) $p->amount,
                'user' => $p->user?->name,
                'note' => $p->note,
            ])->all(),
            'by_method' => $byMethod,
            'by_day' => array_values($byDay),
            'total' => $payments->reduce(fn ($s, $p) => bcadd($s, (string) $p->amount, 2), '0.00'),
        ];
    }

    /**
     * Liquidación de la tasa turística: las estancias con tasa cuya llegada cae
     * en el periodo (el impuesto se devenga al empezar la estancia), con
     * personas, exentas, noches gravadas, estancias (persona × noche) e importe.
     *
     * @return array{rows: array<int, array<string, mixed>>, by_property: array<int, array<string, mixed>>, totals: array<string, mixed>}
     */
    public function touristTax(array $propertyIds, string $from, string $to): array
    {
        $charges = \App\Modules\Reservations\Models\Charge::with('reservation:id,code,holder_name,property_id,arrival,departure,status,unit_id', 'reservation.property:id,name', 'reservation.unit:id,name')
            ->where('category', \App\Modules\TouristTax\TouristTax::CATEGORY)->active()
            ->whereHas('reservation', fn ($q) => $q->whereIn('property_id', $propertyIds))
            ->whereBetween('service_date', [$from, $to])
            ->orderBy('service_date')->get();

        $zero = ['stays' => 0, 'persons' => 0, 'exempt' => 0, 'amount' => '0.00', 'invoiced' => '0.00'];
        $totals = $zero;
        $byProperty = [];
        $rows = [];
        foreach ($charges as $c) {
            $r = $c->reservation;
            $d = $c->tax_detail ?? [];
            $row = [
                'id' => $c->id, 'reservation_id' => $r?->id, 'code' => $r?->code, 'holder' => $r?->holder_name,
                'property' => $r?->property?->name, 'unit' => $r?->unit?->name,
                'arrival' => $r?->arrival?->toDateString(), 'departure' => $r?->departure?->toDateString(),
                'persons' => (int) ($d['persons'] ?? 0), 'exempt' => (int) ($d['exempt'] ?? 0),
                'taxable_nights' => (int) ($d['taxable_nights'] ?? 0), 'stays' => (int) ($d['stays'] ?? 0),
                'rate' => $d['rate'] ?? null, 'amount' => (string) $c->amount, 'invoiced' => (bool) $c->invoice_id,
            ];
            $rows[] = $row;
            $pid = $r?->property_id ?? '';
            $byProperty[$pid] ??= ['property' => $row['property']] + $zero;
            foreach ([&$totals, &$byProperty[$pid]] as &$acc) {
                $acc['stays'] += $row['stays'];
                $acc['persons'] += $row['persons'];
                $acc['exempt'] += $row['exempt'];
                $acc['amount'] = bcadd($acc['amount'], $row['amount'], 2);
                if ($row['invoiced']) {
                    $acc['invoiced'] = bcadd($acc['invoiced'], $row['amount'], 2);
                }
            }
            unset($acc);
        }

        return ['rows' => $rows, 'by_property' => array_values($byProperty), 'totals' => $totals];
    }

    /**
     * Facturas emitidas en el periodo, con el desglose de IVA. Las anuladas
     * salen (con su estado) pero no suman.
     *
     * @return array{rows: array<int, array<string, mixed>>, rates: array<int, string>, totals: array<string, mixed>}
     */
    public function invoices(array $propertyIds, string $from, string $to): array
    {
        $invoices = Invoice::with('lines', 'legalEntity:id,name,tax_id', 'property:id,name')
            ->whereIn('property_id', $propertyIds)
            ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)
            ->orderBy('issue_date')->orderBy('number')->get();
        $rectified = Invoice::whereIn('id', $invoices->pluck('rectified_invoice_id')->filter())->pluck('number', 'id');

        $rates = [];
        $rows = [];
        $totals = ['base' => '0.00', 'vat' => '0.00', 'not_subject' => '0.00', 'total' => '0.00', 'by_rate' => []];
        foreach ($invoices as $inv) {
            $breakdown = [];
            foreach ($inv->vatBreakdown() as $b) {
                $rate = $this->rate($b['rate']);
                $rates[$rate] = true;
                $breakdown[$rate] = ['base' => $b['base'], 'vat' => $b['vat']];
            }
            $counts = $inv->status !== 'voided';
            if ($counts) {
                $totals['base'] = bcadd($totals['base'], (string) $inv->base_total, 2);
                $totals['vat'] = bcadd($totals['vat'], (string) $inv->vat_total, 2);
                $totals['total'] = bcadd($totals['total'], (string) $inv->total, 2);
                $totals['not_subject'] = bcadd($totals['not_subject'], $inv->notSubjectTotal(), 2);
                foreach ($breakdown as $rate => $b) {
                    $totals['by_rate'][$rate]['base'] = bcadd($totals['by_rate'][$rate]['base'] ?? '0', $b['base'], 2);
                    $totals['by_rate'][$rate]['vat'] = bcadd($totals['by_rate'][$rate]['vat'] ?? '0', $b['vat'], 2);
                }
            }
            $rows[] = [
                'id' => $inv->id,
                'issue_date' => $inv->issue_date->toDateString(),
                'number' => $inv->number,
                'type' => $inv->type,
                'entity' => $inv->legalEntity?->name,
                'entity_tax_id' => $inv->legalEntity?->tax_id,
                'property' => $inv->property?->name,
                'customer' => $inv->customer_name,
                'customer_tax_id' => $inv->customer_tax_id,
                'rectifies' => $inv->rectified_invoice_id ? ($rectified[$inv->rectified_invoice_id] ?? null) : null,
                'by_rate' => $breakdown,
                'base' => (string) $inv->base_total,
                'vat' => (string) $inv->vat_total,
                'not_subject' => $inv->notSubjectTotal(),
                'total' => (string) $inv->total,
                'status' => $inv->status,
            ];
        }
        $rates = array_keys($rates);
        sort($rates, SORT_NUMERIC);

        return ['rows' => $rows, 'rates' => array_map('strval', $rates), 'totals' => $totals];
    }

    /**
     * Noches vendidas dentro del rango, con su precio.
     *
     * @return Collection<int, array{date: string, price: float, channel: string, reservation_id: string}>
     */
    private function soldNights(array $propertyIds, string $from, string $to): Collection
    {
        $end = CarbonImmutable::parse($to)->addDay()->toDateString();

        return Reservation::whereIn('property_id', $propertyIds)->whereIn('status', self::SOLD)
            ->whereDate('arrival', '<', $end)->whereDate('departure', '>', $from)
            ->get(['id', 'arrival', 'departure', 'total', 'nightly', 'channel'])
            ->flatMap(function (Reservation $r) use ($from, $to) {
                $count = max(1, $r->nights());
                $nightly = collect($r->nightly ?? [])->pluck('price', 'date');
                // Sin precio por noche (p. ej. reservas de canal), el total repartido.
                $flat = (float) $r->total / $count;
                $out = [];
                for ($d = CarbonImmutable::parse($r->arrival); $d->lt($r->departure); $d = $d->addDay()) {
                    $date = $d->toDateString();
                    if ($date >= $from && $date <= $to) {
                        $out[] = ['date' => $date, 'price' => $nightly->isNotEmpty() ? (float) ($nightly[$date] ?? $flat) : $flat, 'channel' => $r->channel, 'reservation_id' => $r->id];
                    }
                }

                return $out;
            });
    }

    private function kpis(array $b): array
    {
        return [
            'period' => $b['period'],
            'available' => $b['available'],
            'sold' => $b['sold'],
            'occupancy' => $b['available'] ? round($b['sold'] / $b['available'] * 100, 1) : 0.0,
            'revenue' => $this->money($b['revenue']),
            'adr' => $this->money($b['sold'] ? $b['revenue'] / $b['sold'] : 0),
            'revpar' => $this->money($b['available'] ? $b['revenue'] / $b['available'] : 0),
        ];
    }

    private function money(float $n): string
    {
        return number_format(round($n, 2), 2, '.', '');
    }

    /** 10.00 → "10", 4.50 → "4.5" */
    private function rate(mixed $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 2, '.', ''), '0'), '.');
    }
}
