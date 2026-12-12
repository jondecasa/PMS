<?php

namespace App\Modules\Invoicing;

use App\Modules\Groups\Models\ReservationGroup;
use App\Modules\Invoicing\Jobs\SendRecordToAeat;
use App\Modules\Invoicing\Jobs\SendTicketBai;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSeries;
use App\Modules\Invoicing\Models\TicketBaiRecord;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\TicketBai\TicketBaiChain;
use App\Modules\Invoicing\Verifactu\Chain;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * Emisión de facturas con Verifactu o, en sociedades del País Vasco, TicketBAI.
 *
 * Todo ocurre en una transacción con la sociedad bloqueada: número de serie,
 * factura, líneas y registro encadenado (o fichero TicketBAI firmado) se crean
 * juntos o no se crea nada. El envío a la AEAT o a la hacienda foral va
 * después, en cola.
 */
class Invoicing
{
    public function __construct(private Chain $chain, private TicketBaiChain $tbai) {}

    /**
     * Lo que queda por facturar de una reserva: la estancia (si aún no está en
     * ninguna factura y tiene importe) y los cargos vigentes sin factura.
     *
     * @return array{stay: bool, charges: \Illuminate\Support\Collection<int, Charge>}
     */
    public function pending(Reservation $r): array
    {
        return [
            'stay' => ! $r->stay_invoice_id && bccomp((string) $r->total, '0', 2) > 0,
            'charges' => Charge::where('reservation_id', $r->id)->active()->whereNull('invoice_id')->orderBy('service_date')->orderBy('created_at')->get(),
        ];
    }

    /**
     * Factura una reserva: todo lo pendiente o, para dividir la cuenta, solo
     * una parte (la estancia y/o unos cargos concretos). Cada línea queda
     * marcada con su factura; cuando ya no queda nada por facturar, la ficha
     * se cierra (reservations.invoice_id).
     *
     * @param  'F1'|'F2'  $type
     * @param  array{name?: ?string, tax_id?: ?string, address?: ?string, country?: ?string}  $customer
     * @param  array{stay: bool, charges: array<int, string>}|null  $pick  null = todo lo pendiente
     */
    public function issueForReservation(Reservation $r, string $type, array $customer, ?int $userId, ?array $pick = null): Invoice
    {
        $r->loadMissing('property.legalEntity', 'unit', 'ratePlan');
        $entity = $r->property->legalEntity ?? throw new InvoicingError(__('El alojamiento no tiene sociedad fiscal asignada.'));

        if (! in_array($r->status, [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT], true)) {
            throw new InvoicingError(__('Solo se facturan reservas confirmadas, en casa o con la salida hecha.'));
        }
        if ($r->invoice_id) {
            throw new InvoicingError(__('La reserva ya está facturada entera. Para cambiarla, emite una rectificativa.'));
        }

        // Facturando todo lo pendiente, la tasa turística se pone al día antes.
        if ($pick === null) {
            app(\App\Modules\TouristTax\TouristTax::class)->sync($r, $userId);
            $r->refresh();
        }
        [$stay, $charges] = $this->picked($r, $pick);
        $lines = $this->linesFor($r, $stay, $charges);
        $this->assertInvoiceable($lines, $type, $customer);

        $dates = sprintf('%s del %s al %s', $r->property->name, $r->arrival->format('d/m/Y'), $r->departure->format('d/m/Y'));
        $description = $stay ? "Alojamiento en {$dates}" : "Consumos y servicios de la estancia en {$dates}";

        $invoice = DB::transaction(function () use ($r, $entity, $type, $customer, $userId, $lines, $description, $stay, $charges) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($entity->id); // serializa la numeración y la cadena
            // Revalidar dentro del bloqueo: otra petición pudo facturar mientras tanto.
            $fresh = Reservation::whereKey($r->id)->lockForUpdate()->firstOrFail();
            $taken = $fresh->invoice_id || ($stay && $fresh->stay_invoice_id)
                || Charge::whereIn('id', $charges->pluck('id'))->where(fn ($q) => $q->whereNotNull('invoice_id')->orWhereNotNull('voided_at'))->exists();
            if ($taken) {
                throw new InvoicingError(__('Esa parte de la cuenta acaba de facturarse o ha cambiado. Vuelve a abrir la ficha.'));
            }

            $invoice = $this->create($locked, $r, $type, $customer, $description, $lines, $userId);
            if ($stay) {
                $fresh->stay_invoice_id = $invoice->id;
            }
            Charge::whereIn('id', $charges->pluck('id'))->update(['invoice_id' => $invoice->id]);
            // Sin nada más por facturar, la ficha queda cerrada.
            $left = $this->pending($fresh);
            if (! $left['stay'] && $left['charges']->isEmpty()) {
                $fresh->invoice_id = $invoice->id;
            }
            $fresh->save();
            $r->setRawAttributes($fresh->getAttributes(), true);

            return $invoice;
        });

        $this->dispatchSend($invoice);

        return $invoice;
    }

    /**
     * Qué se factura: todo lo pendiente o lo elegido (que tiene que estar pendiente).
     *
     * @return array{0: bool, 1: \Illuminate\Support\Collection<int, Charge>}
     */
    private function picked(Reservation $r, ?array $pick): array
    {
        $pending = $this->pending($r);
        if ($pick === null) {
            return [$pending['stay'], $pending['charges']];
        }
        $stay = (bool) ($pick['stay'] ?? false);
        if ($stay && ! $pending['stay']) {
            throw new InvoicingError(__('El alojamiento ya está en otra factura.'));
        }
        $ids = array_values(array_unique($pick['charges'] ?? []));
        $charges = $pending['charges']->whereIn('id', $ids)->values();
        if ($charges->count() !== count($ids)) {
            throw new InvoicingError(__('Algún cargo elegido ya está facturado, anulado o no es de esta reserva.'));
        }
        if (! $stay && $charges->isEmpty()) {
            throw new InvoicingError(__('Elige qué quieres facturar.'));
        }

        return [$stay, $charges];
    }

    /**
     * Una sola factura para todas las habitaciones de un grupo (quien paga es
     * el contacto del grupo). Cada habitación queda con esa factura.
     *
     * @param  'F1'|'F2'  $type
     * @param  array{name?: ?string, tax_id?: ?string, address?: ?string, country?: ?string}  $customer
     */
    public function issueForGroup(ReservationGroup $group, string $type, array $customer, ?int $userId): Invoice
    {
        $group->loadMissing('property.legalEntity');
        $entity = $group->property->legalEntity ?? throw new InvoicingError(__('El alojamiento no tiene sociedad fiscal asignada.'));
        foreach ($group->activeReservations()->whereNull('invoice_id')->get() as $room) {
            app(\App\Modules\TouristTax\TouristTax::class)->sync($room, $userId);
        }
        $rooms = $group->activeReservations()->with('unit', 'ratePlan')->get()->sortBy(fn ($r) => [$r->unit?->sort, $r->unit?->name])->values();
        if ($rooms->isEmpty()) {
            throw new InvoicingError(__('El grupo no tiene habitaciones que facturar.'));
        }
        if ($rooms->contains(fn ($r) => $r->invoice_id)) {
            throw new InvoicingError(__('Alguna habitación del grupo ya tiene factura. Para facturar el grupo entero, rectifica antes esa factura.'));
        }
        if ($rooms->contains(fn ($r) => ! in_array($r->status, [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT], true))) {
            throw new InvoicingError(__('Solo se facturan reservas confirmadas, en casa o con la salida hecha.'));
        }

        if ($rooms->contains(fn ($r) => $r->stay_invoice_id || Charge::where('reservation_id', $r->id)->whereNotNull('invoice_id')->exists())) {
            throw new InvoicingError(__('Alguna habitación del grupo ya tiene una parte facturada. Factúrala por separado o rectifica antes esa factura.'));
        }
        $lines = $rooms->flatMap(fn (Reservation $r) => $this->linesFor($r, true, $this->pending($r)['charges']))->values()->all();
        $this->assertInvoiceable($lines, $type, $customer);
        $first = $rooms->first();
        $description = sprintf('Grupo %s (%d hab.) en %s del %s al %s', $group->name, $rooms->count(), $group->property->name, $first->arrival->format('d/m/Y'), $first->departure->format('d/m/Y'));

        $invoice = DB::transaction(function () use ($rooms, $first, $entity, $type, $customer, $userId, $lines, $description) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($entity->id);
            if (Reservation::whereIn('id', $rooms->pluck('id'))->lockForUpdate()->whereNotNull('invoice_id')->exists()) {
                throw new InvoicingError(__('El grupo acaba de facturarse.'));
            }
            $invoice = $this->create($locked, $first, $type, $customer, $description, $lines, $userId);
            Reservation::whereIn('id', $rooms->pluck('id'))->update(['invoice_id' => $invoice->id, 'stay_invoice_id' => $invoice->id]);
            Charge::whereIn('reservation_id', $rooms->pluck('id'))->active()->whereNull('invoice_id')->update(['invoice_id' => $invoice->id]);

            return $invoice;
        });

        $this->dispatchSend($invoice);

        return $invoice;
    }

    /** Importe, límite de la simplificada y datos del cliente en la completa. */
    private function assertInvoiceable(array $lines, string $type, array $customer): void
    {
        $total = array_reduce($lines, fn ($s, $l) => bcadd($s, $l['amount'], 2), '0');
        if (bccomp($total, '0', 2) <= 0) {
            throw new InvoicingError(__('No hay importe que facturar.'));
        }
        if ($type === 'F2' && bccomp($total, (string) Invoice::SIMPLIFIED_LIMIT, 2) > 0) {
            throw new InvoicingError(__('La factura simplificada no puede superar 3.000 €: emite una factura completa.'));
        }
        if ($type === 'F1' && (empty($customer['name']) || empty($customer['tax_id']))) {
            throw new InvoicingError(__('La factura completa necesita el nombre y el NIF del cliente.'));
        }
    }

    /**
     * Rectificativa por diferencias (abono), con importes negativos.
     *
     * Total ($refunds = null): abona todo lo que quede de la original, que
     * pasa a «rectificada»; la reserva queda sin factura vigente y puede
     * volver a facturarse.
     *
     * Parcial ($refunds = [id de línea => importe a devolver, IVA incluido]):
     * abona solo eso (un descuento posterior, un consumo mal cobrado...). La
     * original sigue vigente y lo que cubre sigue facturado; puede rectificarse
     * otra vez por lo que quede. Si con esta ya no queda nada, pasa a
     * «rectificada» como con la total.
     *
     * Cada línea de la rectificativa apunta a la línea que corrige. Cuando se
     * abona lo que queda de una línea, la base y la cuota son exactamente las
     * que quedaban (ni un céntimo de diferencia con la original).
     *
     * @param  array<string, string|float>|null  $refunds
     */
    public function rectify(Invoice $original, string $reason, ?int $userId, ?array $refunds = null): Invoice
    {
        if ($original->status !== 'issued' || $original->isRectification()) {
            throw new InvoicingError(__('Solo se pueden rectificar facturas emitidas que no sean ya rectificativas.'));
        }

        $invoice = DB::transaction(function () use ($original, $reason, $userId, $refunds) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($original->legal_entity_id);
            $orig = Invoice::with('lines')->lockForUpdate()->findOrFail($original->id);
            if ($orig->status !== 'issued') {
                throw new InvoicingError(__('La factura ya no está vigente.'));
            }

            $remaining = $this->remainingLines($orig);
            $lines = [];
            $left = '0';
            foreach ($orig->lines as $l) {
                $rem = $remaining[$l->id];
                $want = $refunds === null ? $rem['amount'] : (isset($refunds[$l->id]) ? number_format((float) $refunds[$l->id], 2, '.', '') : '0.00');
                if ($refunds !== null && bccomp($want, '0', 2) !== 0
                    && (bccomp($want, '0', 2) < 0 || bccomp($rem['amount'], '0', 2) <= 0 || bccomp($want, $rem['amount'], 2) > 0)) {
                    throw new InvoicingError(__('En «:line» se pueden devolver como mucho :max.', ['line' => $l->description, 'max' => \App\Support\Money::format(max(0, (float) $rem['amount']))]));
                }
                $left = bcadd($left, bcsub($rem['amount'], $want, 2), 2);
                if (bccomp($want, '0', 2) === 0) {
                    continue;
                }
                $whole = bccomp($want, $rem['amount'], 2) === 0;
                $untouched = $whole && bccomp($rem['amount'], (string) $l->amount, 2) === 0;
                if ($whole) {
                    // Lo que queda de la línea: base y cuota exactas, sin recalcular.
                    [$base, $vat] = [$rem['base'], $rem['vat']];
                } else {
                    $base = $l->not_subject ? $want : number_format(round((float) $want / (1 + (float) $l->vat_rate / 100), 2), 2, '.', '');
                    $vat = bcsub($want, $base, 2);
                }
                $lines[] = [
                    'description' => $untouched ? $l->description : mb_substr('Devolución parcial: '.$l->description, 0, 200),
                    'quantity' => $untouched ? (string) $l->quantity : '1.00',
                    'unit_price' => $untouched ? bcmul((string) $l->unit_price, '-1', 2) : bcmul($want, '-1', 2),
                    'amount' => bcmul($want, '-1', 2),
                    'vat_rate' => (string) $l->vat_rate,
                    'not_subject' => (bool) $l->not_subject,
                    'base' => bcmul($base, '-1', 2),
                    'vat' => bcmul($vat, '-1', 2),
                    'rectifies_line_id' => $l->id,
                ];
            }
            if (! $lines) {
                throw new InvoicingError(__('Elige qué importe quieres rectificar.'));
            }

            $type = $orig->type === 'F2' ? 'R5' : 'R4';
            $customer = ['name' => $orig->customer_name, 'tax_id' => $orig->customer_tax_id, 'address' => $orig->customer_address, 'country' => $orig->customer_country];
            $what = $refunds === null ? 'Rectificación' : 'Rectificación parcial';
            $invoice = $this->create($locked, $orig->reservation, $type, $customer, "{$what} de {$orig->number}: {$reason}", $lines, $userId, $orig, $reason);

            // Sin nada más por rectificar, la original deja de estar vigente y
            // lo que cubría (una reserva entera, una parte o las habitaciones de un grupo) puede volver a facturarse.
            if (bccomp($left, '0', 2) <= 0) {
                $orig->update(['status' => 'rectified']);
                $this->release($orig);
            }

            return $invoice;
        });

        $this->dispatchSend($invoice);

        return $invoice;
    }

    /**
     * Lo que queda por rectificar de cada línea de una factura (importe, base y
     * cuota), descontando sus rectificativas anteriores.
     *
     * @return array<string, array{amount: string, base: string, vat: string}>
     */
    public function remainingLines(Invoice $invoice): array
    {
        $done = \App\Modules\Invoicing\Models\InvoiceLine::whereIn('rectifies_line_id', $invoice->lines->pluck('id'))
            ->selectRaw('rectifies_line_id, sum(amount) as amount, sum(base) as base, sum(vat) as vat')
            ->groupBy('rectifies_line_id')->get()->keyBy('rectifies_line_id');
        $out = [];
        foreach ($invoice->lines as $l) {
            $d = $done->get($l->id);
            $out[$l->id] = [
                'amount' => bcadd((string) $l->amount, (string) ($d->amount ?? '0'), 2),
                'base' => bcadd((string) $l->base, (string) ($d->base ?? '0'), 2),
                'vat' => bcadd((string) $l->vat, (string) ($d->vat ?? '0'), 2),
            ];
        }

        return $out;
    }

    /**
     * Venta sin reserva (TPV): bar, tienda, un servicio a quien no se aloja...
     * Las líneas llegan con su categoría de cargo, que marca el IVA, y su
     * precio con IVA incluido. Con forma de cobro (efectivo, datáfono,
     * transferencia u otro), el cobro queda apuntado con la factura y, si
     * quien la emite tiene la caja abierta en el alojamiento, en su turno. En
     * efectivo la caja abierta es obligatoria.
     *
     * @param  'F1'|'F2'  $type
     * @param  array{name?: ?string, tax_id?: ?string, address?: ?string, country?: ?string}  $customer
     * @param  array<int, array{description: string, quantity: string|float, unit_price: string|float, category: string, product_id?: ?string}>  $items
     */
    public function issueSale(\App\Modules\Properties\Models\Property $property, string $type, array $customer, array $items, ?int $userId, ?string $method = null): Invoice
    {
        $entity = $property->legalEntity ?? throw new InvoicingError(__('El alojamiento no tiene sociedad fiscal asignada.'));
        $lines = array_map(function ($it) {
            $category = Charge::CATEGORIES[$it['category']] ?? throw new InvoicingError(__('Categoría no válida.'));
            $qty = number_format((float) $it['quantity'], 2, '.', '');
            $price = number_format((float) $it['unit_price'], 2, '.', '');

            return [
                'description' => mb_substr(trim($it['description']), 0, 200),
                'quantity' => $qty,
                'unit_price' => $price,
                'amount' => number_format(round((float) $qty * (float) $price, 2), 2, '.', ''),
                'vat_rate' => number_format($category['vat'], 2, '.', ''),
            ];
        }, $items);
        $this->assertInvoiceable($lines, $type, $customer);

        if ($method !== null && ! in_array($method, \App\Modules\Reservations\Models\Payment::MANUAL, true)) {
            throw new InvoicingError(__('Forma de cobro no válida.'));
        }
        $shift = $method ? $this->saleShift($property->id, $property->name, $userId, $method) : null;

        $invoice = DB::transaction(function () use ($entity, $property, $type, $customer, $lines, $userId, $shift, $method) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($entity->id);
            $invoice = $this->create($locked, null, $type, $customer, "Venta en {$property->name}", $lines, $userId, propertyId: $property->id);
            if ($method && bccomp((string) $invoice->total, '0', 2) !== 0) {
                \App\Modules\Reservations\Models\Payment::create([
                    'property_id' => $property->id, 'invoice_id' => $invoice->id, 'amount' => (string) $invoice->total,
                    'method' => $method, 'user_id' => $userId, 'cash_shift_id' => $shift?->id,
                    'note' => "Factura {$invoice->number}", 'paid_at' => now(),
                ]);
            }

            return $invoice;
        });

        $this->dispatchSend($invoice);

        return $invoice;
    }

    /**
     * Anulación: solo para facturas emitidas por error (duplicadas, a quien no
     * era...). Genera un registro de anulación encadenado.
     */
    public function void(Invoice $invoice, string $reason, ?int $userId = null): VerifactuRecord|\App\Modules\Invoicing\Models\TicketBaiRecord
    {
        // Venta del TPV cobrada: se devuelve con la misma forma de cobro (y el efectivo, desde la caja de quien anula).
        $salePayments = \App\Modules\Reservations\Models\Payment::where('invoice_id', $invoice->id)->get();
        $refunds = [];
        foreach ($salePayments->groupBy('method') as $method => $rows) {
            $amount = number_format($rows->sum(fn ($p) => (float) $p->amount), 2, '.', '');
            if (bccomp($amount, '0', 2) === 1) {
                $refunds[] = [$method, $amount, $this->saleShift($invoice->property_id, $invoice->property?->name ?? '', $userId, $method)];
            }
        }

        $record = DB::transaction(function () use ($invoice, $reason, $refunds, $userId) {
            LegalEntity::lockForUpdate()->findOrFail($invoice->legal_entity_id);
            $inv = Invoice::with('legalEntity')->lockForUpdate()->findOrFail($invoice->id);
            if ($inv->status !== 'issued') {
                throw new InvoicingError(__('Solo se pueden anular facturas vigentes.'));
            }
            if (Invoice::where('rectified_invoice_id', $inv->id)->exists()) {
                throw new InvoicingError(__('La factura tiene rectificativas: no se puede anular.'));
            }

            $record = $inv->legalEntity->usesTicketBai() ? $this->tbai->appendAnulacion($inv) : $this->chain->appendAnulacion($inv);
            $inv->update(['status' => 'voided', 'voided_at' => now(), 'void_reason' => $reason]);
            $this->release($inv);
            foreach ($refunds as [$method, $amount, $shift]) {
                \App\Modules\Reservations\Models\Payment::create([
                    'property_id' => $inv->property_id, 'invoice_id' => $inv->id, 'amount' => '-'.$amount, 'method' => $method,
                    'user_id' => $userId, 'cash_shift_id' => $shift?->id, 'note' => "Anulación de la factura {$inv->number}", 'paid_at' => now(),
                ]);
            }

            return $record;
        });

        $record instanceof VerifactuRecord ? SendRecordToAeat::dispatch($record->id) : SendTicketBai::dispatch($record->id);

        return $record;
    }

    /**
     * Corrige el último registro Verifactu de una factura si la AEAT lo ha
     * rechazado: genera uno nuevo con los datos actuales (por ejemplo, tras
     * corregir la razón social de la sociedad) y lo envía. El rechazado se
     * queda como estaba, enlazado con el que lo corrige.
     */
    public function correctRejected(Invoice $invoice): VerifactuRecord
    {
        $record = DB::transaction(function () use ($invoice) {
            $entity = LegalEntity::lockForUpdate()->findOrFail($invoice->legal_entity_id);
            if ($entity->usesTicketBai()) {
                throw new InvoicingError(__('La sociedad factura con TicketBAI: esta corrección es solo para Verifactu.'));
            }
            $last = VerifactuRecord::with('invoice.legalEntity', 'invoice.rectified')->where('invoice_id', $invoice->id)->orderByDesc('sequence')->first();
            if (! $last || $last->status !== 'rejected') {
                throw new InvoicingError(__('Solo se puede corregir un registro que la AEAT haya rechazado.'));
            }

            return $this->chain->appendCorrection($last);
        });

        SendRecordToAeat::dispatch($record->id);

        return $record;
    }

    /**
     * TicketBAI: el último fichero de la factura fue rechazado y se envía otra
     * vez tal cual (certificado, servicio caído, epígrafe o datos de la
     * sociedad corregidos en Configuración). En Bizkaia es la única vía.
     */
    public function resendTicketBai(Invoice $invoice): TicketBaiRecord
    {
        $record = $this->lastRejectedTbai($invoice);
        $record->update(['status' => 'pending']);
        SendTicketBai::dispatch($record->id);

        return $record;
    }

    /**
     * TicketBAI en Araba y Gipuzkoa: subsana un alta rechazada con el servicio
     * Zuzendu (Sujetos y Factura generados de nuevo, misma huella).
     */
    public function correctTicketBai(Invoice $invoice): TicketBaiRecord
    {
        $record = DB::transaction(function () use ($invoice) {
            LegalEntity::lockForUpdate()->findOrFail($invoice->legal_entity_id);
            $last = $this->lastRejectedTbai($invoice);
            $original = $last->kind === 'subsanacion' ? TicketBaiRecord::findOrFail($last->corrects_record_id) : $last;
            if ($original->kind !== 'alta') {
                throw new InvoicingError(__('Solo se subsana el alta de una factura. Una anulación rechazada se reenvía.'));
            }

            return $this->tbai->appendSubsanacion($original->setRelation('invoice', $invoice));
        });
        SendTicketBai::dispatch($record->id);

        return $record;
    }

    private function lastRejectedTbai(Invoice $invoice): TicketBaiRecord
    {
        if (! $invoice->legalEntity->usesTicketBai()) {
            throw new InvoicingError(__('La sociedad no factura con TicketBAI.'));
        }
        $last = TicketBaiRecord::where('invoice_id', $invoice->id)->orderByDesc('sequence')->first();
        if (! $last || $last->status !== 'rejected') {
            throw new InvoicingError(__('Solo se puede corregir un fichero que la hacienda foral haya rechazado.'));
        }

        return $last;
    }

    /**
     * Turno de caja al que va un cobro (o devolución) de una venta del TPV: la
     * caja abierta de quien lo hace en el alojamiento. En efectivo es
     * obligatoria; con tarjeta, transferencia u otro, si no la tiene abierta
     * el cobro se apunta igual, sin turno.
     */
    private function saleShift(string $propertyId, string $propertyName, ?int $userId, string $method): ?\App\Modules\Cash\Models\CashShift
    {
        $shift = $userId ? app(\App\Modules\Cash\CashDrawer::class)->current($userId, $propertyId) : null;
        if (! $shift && $method === 'cash') {
            throw new InvoicingError(__('Para apuntar el cobro en efectivo, abre tu caja en :property (menú «Caja»).', ['property' => $propertyName]));
        }

        return $shift;
    }

    /**
     * Una factura deja de estar vigente (rectificada o anulada): su estancia y
     * sus cargos vuelven a estar pendientes y las fichas que cerraba se abren.
     */
    private function release(Invoice $invoice): void
    {
        $ids = Reservation::where(fn ($q) => $q->where('invoice_id', $invoice->id)->orWhere('stay_invoice_id', $invoice->id))->pluck('id')
            ->merge(Charge::where('invoice_id', $invoice->id)->pluck('reservation_id'))->unique()->values();
        Reservation::whereIn('id', $ids)->update(['invoice_id' => null]);
        Reservation::where('stay_invoice_id', $invoice->id)->update(['stay_invoice_id' => null]);
        Charge::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Charge>  $charges
     * @return array<int, array{description: string, quantity: string, unit_price: string, amount: string, vat_rate: string}>
     */
    private function linesFor(Reservation $r, bool $stay, $charges): array
    {
        $r->loadMissing('unit', 'ratePlan');
        $nights = $r->nights();
        $lines = $stay ? [[
            'description' => sprintf('Alojamiento %s · %d %s (%s–%s)', $r->unit->name, $nights, $nights === 1 ? 'noche' : 'noches', $r->arrival->format('d/m'), $r->departure->format('d/m'))
                .($r->ratePlan ? ' · '.$r->ratePlan->name : ''),
            'quantity' => '1.00',
            'unit_price' => (string) $r->total,
            'amount' => (string) $r->total,
            'vat_rate' => '10.00', // alojamiento: tipo reducido
        ]] : [];
        foreach ($charges as $c) {
            $lines[] = [
                'description' => $c->concept,
                'quantity' => (string) $c->quantity,
                'unit_price' => (string) $c->unit_price,
                'amount' => (string) $c->amount,
                'vat_rate' => (string) $c->vat_rate,
                // La tasa turística va en la factura, pero no sujeta a IVA.
                'not_subject' => $c->category === \App\Modules\TouristTax\TouristTax::CATEGORY,
            ];
        }

        return $lines;
    }

    /**
     * Factura de conceptos libres, sin reserva (p. ej. la suscripción del PMS).
     * Las líneas pueden traer su base y cuota ya calculadas (precios sin IVA).
     *
     * @param  'F1'|'F2'  $type
     * @param  array<int, array{description: string, quantity: string, unit_price: string, amount: string, vat_rate: string, base?: string, vat?: string}>  $lines
     */
    public function issueLines(LegalEntity $entity, string $propertyId, string $type, array $customer, string $description, array $lines, ?int $userId, string $simplifiedLimit): Invoice
    {
        $total = array_reduce($lines, fn ($s, $l) => bcadd($s, $l['amount'], 2), '0');
        if ($type === 'F2' && bccomp($total, $simplifiedLimit, 2) > 0) {
            throw new InvoicingError(__('La factura simplificada no puede superar :simplifiedLimit €: faltan los datos fiscales del cliente.', ['simplifiedLimit' => $simplifiedLimit]));
        }
        if ($type === 'F1' && (empty($customer['name']) || empty($customer['tax_id']))) {
            throw new InvoicingError(__('La factura completa necesita el nombre y el NIF del cliente.'));
        }

        $invoice = DB::transaction(function () use ($entity, $propertyId, $type, $customer, $description, $lines, $userId) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($entity->id);

            return $this->create($locked, null, $type, $customer, $description, $lines, $userId, propertyId: $propertyId);
        });

        $this->dispatchSend($invoice);

        return $invoice;
    }

    private function create(LegalEntity $entity, ?Reservation $r, string $type, array $customer, string $description, array $lines, ?int $userId, ?Invoice $rectified = null, ?string $reason = null, ?string $propertyId = null): Invoice
    {
        $year = (int) now()->format('Y');
        // Serie propia del alojamiento si tiene prefijo; si no, la general de la sociedad.
        $pid = $propertyId ?? $r?->property_id ?? $rectified?->property_id;
        $prefix = $pid ? (string) \App\Modules\Properties\Models\Property::whereKey($pid)->value('invoice_prefix') : '';
        $series = InvoiceSeries::firstOrCreate(
            ['legal_entity_id' => $entity->id, 'prefix' => $prefix, 'code' => InvoiceSeries::CODES[$type], 'year' => $year],
            ['next_number' => 1],
        );
        $series = InvoiceSeries::lockForUpdate()->findOrFail($series->id);
        $number = $series->format($series->next_number);
        $series->increment('next_number');

        // Base y cuota por línea a partir del importe con IVA (redondeo a céntimos),
        // salvo que la línea ya las traiga (precios sin IVA, como la suscripción).
        $computed = array_map(function ($l) {
            if (isset($l['base'], $l['vat'])) {
                return $l;
            }
            $base = number_format(round((float) $l['amount'] / (1 + (float) $l['vat_rate'] / 100), 2), 2, '.', '');

            return $l + ['base' => $base, 'vat' => bcsub($l['amount'], $base, 2)];
        }, $lines);

        $sum = fn (string $k) => array_reduce($computed, fn ($s, $l) => bcadd($s, $l[$k], 2), '0');

        $invoice = Invoice::create([
            'legal_entity_id' => $entity->id,
            'property_id' => $propertyId ?? $r?->property_id ?? $rectified?->property_id,
            'reservation_id' => $r?->id,
            'series_id' => $series->id,
            'number' => $number,
            'type' => $type,
            'rectified_invoice_id' => $rectified?->id,
            'rectification_reason' => $reason,
            'issue_date' => now()->toDateString(),
            'customer_name' => $customer['name'] ?? null,
            'customer_tax_id' => isset($customer['tax_id']) ? strtoupper(trim($customer['tax_id'])) : null,
            'customer_address' => $customer['address'] ?? null,
            'customer_country' => $customer['country'] ?? (isset($customer['tax_id']) ? 'ES' : null),
            'description' => mb_substr($description, 0, 500),
            'base_total' => array_reduce($computed, fn ($s, $l) => empty($l['not_subject']) ? bcadd($s, $l['base'], 2) : $s, '0'), // sin lo no sujeto (tasa turística)
            'vat_total' => $sum('vat'),
            'total' => $sum('amount'),
            'created_by' => $userId,
        ]);

        foreach ($computed as $i => $l) {
            $invoice->lines()->create([...$l, 'position' => $i + 1]);
        }

        $invoice->load('lines', 'legalEntity', 'rectified');
        $entity->usesTicketBai() ? $this->tbai->appendAlta($invoice) : $this->chain->appendAlta($invoice);

        return $invoice;
    }

    private function dispatchSend(Invoice $invoice): void
    {
        if ($tbai = $invoice->tbaiAlta()->first()) {
            SendTicketBai::dispatch($tbai->id);
        } elseif ($record = $invoice->altaRecord()->first()) {
            SendRecordToAeat::dispatch($record->id);
        }
    }
}
