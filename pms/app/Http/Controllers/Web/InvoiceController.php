<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Verifactu\Chain;
use App\Modules\Invoicing\Verifactu\QrCode;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Facturas: emitir desde la reserva, listar, ver/imprimir, rectificar y anular. */
class InvoiceController extends Controller
{
    public function __construct(private Invoicing $invoicing, private PropertyAccess $access) {}

    public function index(Request $request, Chain $chain, \App\Modules\Invoicing\TicketBai\TicketBaiChain $tbai): Response
    {
        $ids = $this->access->scopeIds($request);
        $q = trim((string) $request->query('q', ''));

        $invoices = Invoice::with('legalEntity:id,name', 'property:id,name', 'altaRecord:id,invoice_id,status,aeat_csv', 'tbaiAlta:id,invoice_id,status')
            ->whereIn('property_id', $ids)
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('customer_name', 'like', "%{$q}%")->orWhere('description', 'like', "%{$q}%")))
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->map(fn (Invoice $i) => [
                ...$i->only('id', 'number', 'type', 'customer_name', 'description', 'total', 'status'),
                'issue_date' => $i->issue_date->toDateString(), // como fecha, sin hora: en JSON el objeto saldría en UTC (un día antes)
                'entity' => $i->legalEntity->name,
                'property' => $i->property->name,
                'aeat' => $i->tbaiAlta?->status ?? $i->altaRecord?->status,
            ]);

        // Integridad de la cadena de cada sociedad visible (se recalculan todas las huellas).
        $entityIds = \App\Modules\Properties\Models\Property::whereIn('id', $ids)->pluck('legal_entity_id')->unique()->filter();
        $chains = LegalEntity::whereIn('id', $entityIds)->orderBy('name')->get()->map(function ($e) use ($chain, $tbai) {
            $model = $e->usesTicketBai() ? \App\Modules\Invoicing\Models\TicketBaiRecord::class : \App\Modules\Invoicing\Models\VerifactuRecord::class;

            return [
                'name' => $e->name,
                'tax_id' => $e->tax_id,
                'system' => $e->tax_system,
                'territory' => $e->tbai_territory,
                'records' => $model::where('legal_entity_id', $e->id)->count(),
                'pending' => $model::where('legal_entity_id', $e->id)->where('status', '!=', 'accepted')->count(),
                'rejected' => $model::where('legal_entity_id', $e->id)->where('status', 'rejected')->count(),
                'errors' => $e->usesTicketBai() ? $tbai->verify($e) : $chain->verify($e),
            ];
        });

        return Inertia::render('Invoices', [
            'invoices' => $invoices,
            'chains' => $chains,
            'q' => $q,
            'mode' => config('verifactu.mode'),
            'tbai_mode' => config('ticketbai.mode'),
        ]);
    }

    public function show(Invoice $invoice): Response
    {
        $invoice->load('lines', 'legalEntity', 'property', 'rectified:id,number,issue_date', 'records', 'tbaiRecords', 'reservation:id,code,holder_name');

        return Inertia::render('InvoiceView', self::viewProps($invoice));
    }

    /** Datos de la factura para la vista imprimible (también la usa el cliente para sus facturas de suscripción). */
    public static function viewProps(Invoice $invoice): array
    {
        $tbaiAlta = $invoice->relationLoaded('tbaiRecords') ? $invoice->tbaiRecords->firstWhere('kind', 'alta') : $invoice->tbaiAlta;
        $tbai = $tbaiAlta ? [
            'id' => $tbaiAlta->tbai_id,
            'territory' => $tbaiAlta->territory,
            'qr_url' => $tbaiAlta->qr_url,
            'qr_svg' => \App\Modules\Invoicing\TicketBai\Identifier::svg($tbaiAlta->qr_url),
            'records' => ($invoice->relationLoaded('tbaiRecords') ? $invoice->tbaiRecords : collect([$tbaiAlta]))
                ->map->only('kind', 'sequence', 'tbai_id', 'territory', 'status', 'response_code', 'response', 'xml')->values(),
            'mode' => config('ticketbai.mode'),
        ] : null;

        return [
            'invoice' => [
                ...$invoice->only('id', 'number', 'type', 'description', 'customer_name', 'customer_tax_id', 'customer_address', 'customer_country',
                    'base_total', 'vat_total', 'total', 'status', 'void_reason', 'rectification_reason'),
                'type_label' => Invoice::TYPES[$invoice->type],
                'issue_date' => $invoice->issue_date->toDateString(),
                'entity' => $invoice->legalEntity->only('name', 'tax_id', 'address', 'postal_code', 'city', 'province'),
                'property' => $invoice->property->only('name', 'address', 'city'),
                'rectified' => $invoice->rectified?->only('id', 'number'),
                'reservation' => $invoice->reservation?->only('code', 'holder_name'),
                'lines' => $invoice->lines->map->only('description', 'quantity', 'unit_price', 'amount', 'vat_rate', 'not_subject'),
                'not_subject_total' => $invoice->notSubjectTotal(),
                'breakdown' => $invoice->vatBreakdown(),
                'records' => $invoice->records->map->only('id', 'kind', 'sequence', 'hash', 'previous_hash', 'generated_at', 'status', 'aeat_csv', 'aeat_response', 'corrects_record_id', 'flags', 'xml'),
            ],
            // TicketBAI (País Vasco) en lugar del QR de Verifactu.
            'tbai' => $tbai,
            'qr_svg' => $tbai ? '' : QrCode::svg($invoice),
            'qr_url' => $tbai ? '' : QrCode::url($invoice),
            'mode' => config('verifactu.mode'),
        ];
    }

    public function storeForReservation(Request $request, Reservation $reservation): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:F1,F2'],
            'customer_name' => ['required_if:type,F1', 'nullable', 'string', 'max:160'],
            'customer_tax_id' => ['required_if:type,F1', 'nullable', 'string', 'max:20', 'regex:/^[A-Z0-9]{5,20}$/i'],
            'customer_address' => ['nullable', 'string', 'max:200'],
            'customer_country' => ['nullable', 'string', 'size:2'],
            // Dividir la cuenta: solo la estancia y/o unos cargos. Sin «split», todo lo pendiente.
            'split' => ['nullable', 'boolean'],
            'stay' => ['nullable', 'boolean'],
            'charges' => ['nullable', 'array', 'max:500'],
            'charges.*' => ['uuid'],
        ], [
            'customer_name.required_if' => 'La factura completa necesita el nombre o razón social.',
            'customer_tax_id.required_if' => 'La factura completa necesita el NIF del cliente.',
            'customer_tax_id.regex' => 'NIF no válido.',
        ]);

        $invoice = $this->invoicing->issueForReservation($reservation, $data['type'], [
            'name' => $data['customer_name'] ?? null,
            'tax_id' => $data['customer_tax_id'] ?? null,
            'address' => $data['customer_address'] ?? null,
            'country' => isset($data['customer_country']) ? strtoupper($data['customer_country']) : null,
        ], $request->user()->id, $request->boolean('split') ? ['stay' => $request->boolean('stay'), 'charges' => $data['charges'] ?? []] : null);

        return back()->with('success', __('Factura :number emitida (:total).', ['number' => $invoice->number, 'total' => \App\Support\Money::format($invoice->total)]))->with('invoice', $invoice->id);
    }

    public function rectify(Request $request, Invoice $invoice): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']])['reason'];
        $r = $this->invoicing->rectify($invoice, $reason, $request->user()->id);

        return redirect("/invoices/{$r->id}")->with('success', __('Rectificativa :number emitida. La reserva puede volver a facturarse.', ['number' => $r->number]));
    }

    public function void(Request $request, Invoice $invoice): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']])['reason'];
        $this->invoicing->void($invoice, $reason);

        return back()->with('success', __('Factura :number anulada. Se ha generado el registro de anulación.', ['number' => $invoice->number]));
    }

    /** Corrige el registro rechazado por la AEAT con uno nuevo y lo reenvía. */
    public function resubmit(Invoice $invoice): RedirectResponse
    {
        $record = $this->invoicing->correctRejected($invoice);

        return back()->with('success', __('Se ha generado el registro #:n, que corrige el rechazado, y se ha enviado a la AEAT.', ['n' => $record->sequence]));
    }
}
