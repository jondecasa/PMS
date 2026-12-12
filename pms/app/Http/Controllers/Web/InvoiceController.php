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

    /** Venta sin reserva (TPV): bar, tienda, servicios sueltos. */
    public function create(Request $request): Response
    {
        $user = $request->user();
        $props = $this->access->allowed($user)->whereNotNull('legal_entity_id')->values();
        $products = \App\Modules\Products\Models\Product::whereIn('property_id', $props->pluck('id'))->where('active', true)
            ->where('pricing', 'unit')->orderBy('sort')->orderBy('name')->get()->groupBy('property_id');
        $open = \App\Modules\Cash\Models\CashShift::where('user_id', $user->id)->whereNull('closed_at')->pluck('property_id');

        return Inertia::render('InvoiceNew', [
            'properties' => $props->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'cash_open' => $open->contains($p->id),
                'products' => ($products[$p->id] ?? collect())->map(fn ($x) => $x->only('id', 'name', 'price', 'category'))->values(),
            ]),
            'selected' => $this->access->selected($request),
            'categories' => collect(\App\Modules\Reservations\Models\Charge::CATEGORIES)->map(fn ($c) => ['label' => __($c['label']), 'vat' => $c['vat']]),
            'limit' => Invoice::SIMPLIFIED_LIMIT,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'type' => ['required', 'in:F1,F2'],
            'customer_name' => ['required_if:type,F1', 'nullable', 'string', 'max:160'],
            'customer_tax_id' => ['required_if:type,F1', 'nullable', 'string', 'max:20', 'regex:/^[A-Z0-9]{5,20}$/i'],
            'customer_address' => ['nullable', 'string', 'max:200'],
            'customer_country' => ['nullable', 'string', 'size:2'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:200'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.01', 'max:9999'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999'],
            'lines.*.category' => ['required', 'in:'.implode(',', array_keys(\App\Modules\Reservations\Models\Charge::CATEGORIES))],
            'payment_method' => ['nullable', 'in:'.implode(',', \App\Modules\Reservations\Models\Payment::MANUAL)],
            'cash' => ['nullable', 'boolean'], // antiguo: equivale a payment_method=cash
        ], [
            'customer_name.required_if' => 'La factura completa necesita el nombre o razón social.',
            'customer_tax_id.required_if' => 'La factura completa necesita el NIF del cliente.',
            'customer_tax_id.regex' => 'NIF no válido.',
        ]);
        $this->access->assert($request->user(), $data['property_id']);
        $property = \App\Modules\Properties\Models\Property::with('legalEntity')->findOrFail($data['property_id']);

        $invoice = $this->invoicing->issueSale($property, $data['type'], [
            'name' => $data['customer_name'] ?? null,
            'tax_id' => isset($data['customer_tax_id']) ? strtoupper($data['customer_tax_id']) : null,
            'address' => $data['customer_address'] ?? null,
            'country' => isset($data['customer_country']) ? strtoupper($data['customer_country']) : null,
        ], $data['lines'], $request->user()->id, $data['payment_method'] ?? ($request->boolean('cash') ? 'cash' : null));

        return redirect("/invoices/{$invoice->id}")->with('success', __('Factura :number emitida (:total).', ['number' => $invoice->number, 'total' => \App\Support\Money::format($invoice->total)]));
    }

    public function show(Invoice $invoice): Response
    {
        $invoice->load('lines', 'legalEntity', 'property', 'rectified:id,number,issue_date', 'records', 'tbaiRecords', 'reservation:id,code,holder_name');
        $remaining = $this->invoicing->remainingLines($invoice);
        $props = self::viewProps($invoice);
        $props['invoice']['lines'] = $invoice->lines->map(fn ($l) => [...$l->only('id', 'description', 'quantity', 'unit_price', 'amount', 'vat_rate', 'not_subject'), 'remaining' => $remaining[$l->id]['amount']]);
        $props['invoice']['rectifications'] = Invoice::where('rectified_invoice_id', $invoice->id)->orderBy('number')->get(['id', 'number', 'total', 'issue_date'])
            ->map(fn ($r) => [...$r->only('id', 'number', 'total'), 'issue_date' => $r->issue_date->toDateString()]);

        return Inertia::render('InvoiceView', $props);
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
                ->map->only('id', 'kind', 'sequence', 'tbai_id', 'territory', 'status', 'response_code', 'response', 'xml', 'corrects_record_id')->values(),
            'mode' => config('ticketbai.mode'),
            'zuzendu' => \App\Modules\Invoicing\TicketBai\Territory::hasZuzendu($tbaiAlta->territory),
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
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            // Parcial: importe a devolver (IVA incluido) por línea de la original.
            'lines' => ['nullable', 'array', 'max:500'],
            'lines.*' => ['nullable', 'numeric', 'min:0'],
        ]);
        $partial = $request->has('lines');
        $r = $this->invoicing->rectify($invoice, $data['reason'], $request->user()->id, $partial ? array_filter($data['lines'] ?? [], fn ($v) => (float) $v > 0) : null);

        return redirect("/invoices/{$r->id}")->with('success', $invoice->fresh()->status === 'rectified'
            ? __('Rectificativa :number emitida. La reserva puede volver a facturarse.', ['number' => $r->number])
            : __('Rectificativa parcial :number emitida. La factura original sigue vigente por el resto.', ['number' => $r->number]));
    }

    public function void(Request $request, Invoice $invoice): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']])['reason'];
        $this->invoicing->void($invoice, $reason, $request->user()->id);

        return back()->with('success', __('Factura :number anulada. Se ha generado el registro de anulación.', ['number' => $invoice->number]));
    }

    /** Corrige el registro rechazado por la AEAT con uno nuevo y lo reenvía. */
    public function resubmit(Invoice $invoice): RedirectResponse
    {
        $record = $this->invoicing->correctRejected($invoice);

        return back()->with('success', __('Se ha generado el registro #:n, que corrige el rechazado, y se ha enviado a la AEAT.', ['n' => $record->sequence]));
    }

    /** TicketBAI: vuelve a enviar tal cual el fichero rechazado. */
    public function resendTicketBai(Invoice $invoice): RedirectResponse
    {
        $record = $this->invoicing->resendTicketBai($invoice);

        return back()->with('success', __('El fichero TicketBAI #:n se ha vuelto a enviar a la hacienda foral.', ['n' => $record->sequence]));
    }

    /** TicketBAI (Araba y Gipuzkoa): subsana el alta rechazada con el servicio Zuzendu. */
    public function correctTicketBai(Invoice $invoice): RedirectResponse
    {
        $record = $this->invoicing->correctTicketBai($invoice);

        return back()->with('success', __('Se ha generado el fichero de subsanación #:n y se ha enviado a la hacienda foral.', ['n' => $record->sequence]));
    }
}
