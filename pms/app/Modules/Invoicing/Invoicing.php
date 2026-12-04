<?php

namespace App\Modules\Invoicing;

use App\Modules\Groups\Models\ReservationGroup;
use App\Modules\Invoicing\Jobs\SendRecordToAeat;
use App\Modules\Invoicing\Jobs\SendTicketBai;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\InvoiceSeries;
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
     * Factura la ficha completa de una reserva (alojamiento + extras no anulados).
     *
     * @param  'F1'|'F2'  $type
     * @param  array{name?: ?string, tax_id?: ?string, address?: ?string, country?: ?string}  $customer
     */
    public function issueForReservation(Reservation $r, string $type, array $customer, ?int $userId): Invoice
    {
        $r->loadMissing('property.legalEntity', 'unit');
        $entity = $r->property->legalEntity ?? throw new InvoicingError(__('El alojamiento no tiene sociedad fiscal asignada.'));

        if (! in_array($r->status, [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT], true)) {
            throw new InvoicingError(__('Solo se facturan reservas confirmadas, en casa o con la salida hecha.'));
        }
        if ($r->invoice_id) {
            throw new InvoicingError(__('La reserva ya tiene factura. Para cambiarla, emite una rectificativa.'));
        }

        $lines = $this->linesFor($r);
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

        $description = sprintf('Alojamiento en %s del %s al %s', $r->property->name, $r->arrival->format('d/m/Y'), $r->departure->format('d/m/Y'));

        $invoice = DB::transaction(function () use ($r, $entity, $type, $customer, $userId, $lines, $description) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($entity->id); // serializa la numeración y la cadena
            // Revalidar dentro del bloqueo: otra petición pudo facturar mientras tanto.
            if (Reservation::whereKey($r->id)->lockForUpdate()->value('invoice_id')) {
                throw new InvoicingError(__('La reserva acaba de facturarse.'));
            }

            $invoice = $this->create($locked, $r, $type, $customer, $description, $lines, $userId);
            $r->forceFill(['invoice_id' => $invoice->id])->save();

            return $invoice;
        });

        $this->dispatchSend($invoice);

        return $invoice;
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

        $lines = $rooms->flatMap(fn (Reservation $r) => $this->linesFor($r))->values()->all();
        $this->assertInvoiceable($lines, $type, $customer);
        $first = $rooms->first();
        $description = sprintf('Grupo %s (%d hab.) en %s del %s al %s', $group->name, $rooms->count(), $group->property->name, $first->arrival->format('d/m/Y'), $first->departure->format('d/m/Y'));

        $invoice = DB::transaction(function () use ($rooms, $first, $entity, $type, $customer, $userId, $lines, $description) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($entity->id);
            if (Reservation::whereIn('id', $rooms->pluck('id'))->lockForUpdate()->whereNotNull('invoice_id')->exists()) {
                throw new InvoicingError(__('El grupo acaba de facturarse.'));
            }
            $invoice = $this->create($locked, $first, $type, $customer, $description, $lines, $userId);
            Reservation::whereIn('id', $rooms->pluck('id'))->update(['invoice_id' => $invoice->id]);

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
     * Rectificativa total por diferencias (abono): anula económicamente la
     * factura original con importes negativos. La reserva queda sin factura
     * vigente y puede volver a facturarse.
     */
    public function rectify(Invoice $original, string $reason, ?int $userId): Invoice
    {
        if ($original->status !== 'issued' || $original->isRectification()) {
            throw new InvoicingError(__('Solo se pueden rectificar facturas emitidas que no sean ya rectificativas.'));
        }

        $invoice = DB::transaction(function () use ($original, $reason, $userId) {
            $locked = LegalEntity::lockForUpdate()->findOrFail($original->legal_entity_id);
            $orig = Invoice::with('lines')->lockForUpdate()->findOrFail($original->id);
            if ($orig->status !== 'issued') {
                throw new InvoicingError(__('La factura ya no está vigente.'));
            }

            $lines = $orig->lines->map(fn ($l) => [
                'description' => $l->description,
                'quantity' => $l->quantity,
                'unit_price' => bcmul((string) $l->unit_price, '-1', 2),
                'amount' => bcmul((string) $l->amount, '-1', 2),
                'vat_rate' => (string) $l->vat_rate,
                // Base y cuota exactas de la original, en negativo (sin recalcular: ni un céntimo de diferencia).
                'base' => bcmul((string) $l->base, '-1', 2),
                'vat' => bcmul((string) $l->vat, '-1', 2),
            ])->all();

            $type = $orig->type === 'F2' ? 'R5' : 'R4';
            $customer = ['name' => $orig->customer_name, 'tax_id' => $orig->customer_tax_id, 'address' => $orig->customer_address, 'country' => $orig->customer_country];
            $invoice = $this->create($locked, $orig->reservation, $type, $customer, "Rectificación de {$orig->number}: {$reason}", $lines, $userId, $orig, $reason);

            $orig->update(['status' => 'rectified']);
            // Todas las reservas que cubría (una, o las habitaciones de un grupo) pueden volver a facturarse.
            Reservation::where('invoice_id', $orig->id)->update(['invoice_id' => null]);

            return $invoice;
        });

        $this->dispatchSend($invoice);

        return $invoice;
    }

    /**
     * Anulación: solo para facturas emitidas por error (duplicadas, a quien no
     * era...). Genera un registro de anulación encadenado.
     */
    public function void(Invoice $invoice, string $reason): VerifactuRecord|\App\Modules\Invoicing\Models\TicketBaiRecord
    {
        $record = DB::transaction(function () use ($invoice, $reason) {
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
            Reservation::whereKey($inv->reservation_id)->where('invoice_id', $inv->id)->update(['invoice_id' => null]);

            return $record;
        });

        $record instanceof VerifactuRecord ? SendRecordToAeat::dispatch($record->id) : SendTicketBai::dispatch($record->id);

        return $record;
    }

    /** @return array<int, array{description: string, quantity: string, unit_price: string, amount: string, vat_rate: string}> */
    private function linesFor(Reservation $r): array
    {
        $nights = $r->nights();
        $lines = [[
            'description' => sprintf('Alojamiento %s · %d %s (%s–%s)', $r->unit->name, $nights, $nights === 1 ? 'noche' : 'noches', $r->arrival->format('d/m'), $r->departure->format('d/m'))
                .($r->ratePlan ? ' · '.$r->ratePlan->name : ''),
            'quantity' => '1.00',
            'unit_price' => (string) $r->total,
            'amount' => (string) $r->total,
            'vat_rate' => '10.00', // alojamiento: tipo reducido
        ]];
        foreach (Charge::where('reservation_id', $r->id)->active()->orderBy('service_date')->get() as $c) {
            $lines[] = [
                'description' => $c->concept,
                'quantity' => (string) $c->quantity,
                'unit_price' => (string) $c->unit_price,
                'amount' => (string) $c->amount,
                'vat_rate' => (string) $c->vat_rate,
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
            'base_total' => $sum('base'),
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
