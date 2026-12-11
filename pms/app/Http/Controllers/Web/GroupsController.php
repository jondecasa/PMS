<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Groups\Groups;
use App\Modules\Groups\Models\ReservationGroup;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reservas de grupo: alta, rooming list, cobro al grupo, factura única y cancelación. */
class GroupsController extends Controller
{
    public function __construct(private Groups $groups, private PropertyAccess $access, private FrontDesk $desk) {}

    public function index(Request $request): Response
    {
        $past = $request->boolean('pasados');
        $today = today()->toDateString();
        $groups = ReservationGroup::with('property:id,name')
            ->whereIn('property_id', $this->access->scopeIds($request))
            ->withMin('activeReservations as arrival', 'arrival')->withMax('activeReservations as departure', 'departure')
            ->withCount('activeReservations as rooms')
            ->get()
            ->filter(fn ($g) => $g->rooms > 0 && ($past ? $g->departure < $today : $g->departure >= $today))
            ->sortBy('arrival', descending: $past)->values();

        return Inertia::render('Groups', [
            'past' => $past,
            'groups' => $groups->map(fn (ReservationGroup $g) => [
                'id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'contact' => $g->contact_name, 'property' => $g->property?->name,
                'arrival' => substr((string) $g->arrival, 0, 10), 'departure' => substr((string) $g->departure, 0, 10), 'rooms' => $g->rooms,
                ...$this->groups->summary($g),
            ]),
        ]);
    }

    /** Unidades libres para el alta de un grupo (JSON). */
    public function available(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'adults' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);
        $this->access->assert($request->user(), $data['property_id']);

        return response()->json($this->groups->available(Property::findOrFail($data['property_id']), $data['arrival'], $data['departure'], (int) ($data['adults'] ?? 2)));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'property_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:120'],
            'arrival' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'contact_name' => ['required', 'string', 'max:160'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'contact_phone' => ['nullable', 'string', 'max:32'],
            'channel' => ['required', 'in:direct,booking,airbnb,expedia,other'],
            'rate_plan_id' => ['nullable', 'uuid'],
            'locale' => ['nullable', 'in:es,en'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'override_restrictions' => ['nullable', 'boolean'],
            'rooms' => ['required', 'array', 'min:2', 'max:'.Groups::MAX_ROOMS],
            'rooms.*.unit_id' => ['required', 'uuid', 'distinct'],
            'rooms.*.adults' => ['required', 'integer', 'min:1', 'max:20'],
            'rooms.*.children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'rooms.*.guest_name' => ['nullable', 'string', 'max:160'],
        ], [
            'rooms.min' => __('Un grupo tiene al menos dos habitaciones.'),
            'rooms.*.unit_id.distinct' => __('Una misma unidad no puede ir dos veces en el grupo.'),
        ]);
        $this->access->assert($request->user(), $data['property_id']);
        $data['override_restrictions'] = $request->boolean('override_restrictions');

        $group = $this->groups->create($data);

        return redirect("/groups/{$group->id}")->with('success', __('Grupo :code creado: :n habitaciones.', ['code' => $group->code, 'n' => count($data['rooms'])]));
    }

    public function show(ReservationGroup $group): Response
    {
        $group->load('property:id,name,legal_entity_id', 'property.legalEntity:id,name,tax_id', 'customer');
        $rooms = $group->reservations()->with('unit:id,name,sort,unit_type_id', 'unit.unitType:id,name,capacity')->get()
            ->sortBy(fn ($r) => [$r->status === Reservation::CANCELLED, $r->unit?->sort, $r->unit?->name])->values();
        $first = $rooms->first();
        $invoiceIds = $rooms->pluck('invoice_id')->filter()->unique();

        return Inertia::render('Group', [
            'group' => [
                ...$group->only('id', 'code', 'name', 'contact_name', 'contact_email', 'contact_phone', 'notes', 'customer_id'),
                'property' => $group->property->only('id', 'name'),
                'arrival' => $first?->arrival->toDateString(),
                'departure' => $first?->departure->toDateString(),
                'nights' => $first?->nights(),
                'can_invoice' => (bool) $group->property->legalEntity?->tax_id,
            ],
            'rooms' => $rooms->map(fn (Reservation $r) => [
                'id' => $r->id, 'code' => $r->code, 'holder_name' => $r->holder_name, 'status' => $r->status,
                'unit' => $r->unit?->name, 'type' => $r->unit?->unitType?->name, 'adults' => $r->adults, 'children' => $r->children,
                'total' => number_format((float) $r->total + (float) $r->extras, 2, '.', ''), 'paid' => (string) $r->paid,
                'balance' => $this->desk->balance($r), 'invoice_id' => $r->invoice_id,
            ]),
            'summary' => $this->groups->summary($group),
            'invoices' => \App\Modules\Invoicing\Models\Invoice::whereIn('id', $invoiceIds)->get(['id', 'number', 'total', 'status']),
            'payment_methods' => collect(Payment::MANUAL)->mapWithKeys(fn ($m) => [$m => __(Payment::METHODS[$m])]),
        ]);
    }

    public function rooming(Request $request, ReservationGroup $group): RedirectResponse
    {
        $data = $request->validate(['names' => ['required', 'array', 'max:'.Groups::MAX_ROOMS], 'names.*' => ['nullable', 'string', 'max:160']]);
        $n = $this->groups->rooming($group, array_filter($data['names'], fn ($v) => is_string($v)));

        return back()->with('success', trans_choice('Rooming list guardada: :n nombre cambiado.|Rooming list guardada: :n nombres cambiados.', $n, ['n' => $n]));
    }

    public function addRoom(Request $request, ReservationGroup $group): RedirectResponse
    {
        $room = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'guest_name' => ['nullable', 'string', 'max:160'],
        ]);
        $r = $this->groups->addRoom($group, $room);

        return back()->with('success', __('Habitación :unit añadida al grupo.', ['unit' => $r->unit->name]));
    }

    public function pay(Request $request, ReservationGroup $group): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'method' => ['required', 'in:'.implode(',', Payment::MANUAL)],
        ]);
        $amount = number_format((float) $data['amount'], 2, '.', '');
        $rooms = $this->groups->pay($group, $amount, $data['method']);

        return back()->with('success', __('Cobro de :amount repartido entre :n habitaciones.', ['amount' => Money::format($amount), 'n' => $rooms->count()]));
    }

    public function invoice(Request $request, ReservationGroup $group, Invoicing $invoicing): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:F1,F2'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_tax_id' => ['nullable', 'string', 'max:20'],
            'customer_address' => ['nullable', 'string', 'max:250'],
            'customer_country' => ['nullable', 'string', 'size:2'],
        ]);
        $invoice = $invoicing->issueForGroup($group, $data['type'], [
            'name' => $data['customer_name'] ?? null,
            'tax_id' => $data['customer_tax_id'] ?? null,
            'address' => $data['customer_address'] ?? null,
            'country' => isset($data['customer_country']) ? strtoupper($data['customer_country']) : null,
        ], $request->user()->id);

        return back()->with('success', __('Factura :number emitida (:total).', ['number' => $invoice->number, 'total' => Money::format($invoice->total)]))->with('invoice', $invoice->id);
    }

    public function cancel(ReservationGroup $group): RedirectResponse
    {
        $n = $this->groups->cancel($group);

        return back()->with('success', trans_choice('Grupo cancelado: :n habitación cancelada.|Grupo cancelado: :n habitaciones canceladas.', $n, ['n' => $n]));
    }

    /** Rooming list en CSV (Excel en español: «;» y UTF-8 con BOM). */
    public function csv(ReservationGroup $group): StreamedResponse
    {
        $rooms = $group->reservations()->with('unit:id,name,sort,unit_type_id', 'unit.unitType:id,name')->where('status', '!=', Reservation::CANCELLED)->get()
            ->sortBy(fn ($r) => [$r->unit?->sort, $r->unit?->name]);

        return response()->streamDownload(function () use ($rooms) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\u{FEFF}");
            fputcsv($out, [__('Unidad'), __('Tipología'), __('Huésped'), __('Adultos'), __('Niños'), __('Llegada'), __('Salida'), __('Localizador')], ';');
            foreach ($rooms as $r) {
                fputcsv($out, [$r->unit?->name, $r->unit?->unitType?->name, $r->holder_name, $r->adults, $r->children, $r->arrival->format('d/m/Y'), $r->departure->format('d/m/Y'), $r->code], ';');
            }
            fclose($out);
        }, "rooming-{$group->code}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
