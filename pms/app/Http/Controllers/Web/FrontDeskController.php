<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Housekeeping\Housekeeping;
use App\Modules\Housekeeping\Models\HousekeepingLog;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\Folio;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Actions\MoveReservation;
use App\Modules\Reservations\Actions\OnlineCheckin;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Reservations\PlanningQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Pantallas de recepción. Todo va filtrado por el cliente activo. */
class FrontDeskController extends Controller
{
    public function __construct(private FrontDesk $desk, private PropertyAccess $access) {}

    /** Hoy: del alojamiento seleccionado o de todos los que ve el usuario (vista conjunta). */
    public function today(Request $request): Response
    {
        $today = now()->toDateString();
        $ids = $this->access->scopeIds($request);
        $units = Unit::with('unitType:id,name', 'property:id,name')->whereIn('property_id', $ids)
            ->orderBy('property_id')->orderBy('sort')->get();

        $in = fn () => Reservation::whereIn('property_id', $ids);
        $base = $in()->with('unit:id,name', 'property:id,name')->select(PlanningQuery::RESERVATION_FIELDS);

        $arrivals = (clone $base)->where('arrival', $today)->where('status', Reservation::CONFIRMED)->orderBy('holder_name')->get();
        $departures = (clone $base)->where('departure', $today)->where('status', Reservation::CHECKED_IN)->orderBy('holder_name')->get();
        $inHouse = (clone $base)->where('status', Reservation::CHECKED_IN)->where('departure', '>', $today)->orderBy('departure')->get();

        return Inertia::render('Today', [
            'today' => $today,
            'stats' => [
                'units' => $units->count(),
                'occupied' => $in()->whereIn('status', Reservation::BLOCKING)->where('arrival', '<=', $today)->where('departure', '>', $today)->count(),
                'arrivals_done' => $in()->where('arrival', $today)->where('status', Reservation::CHECKED_IN)->count(),
                'departures_done' => $in()->where('departure', $today)->where('status', Reservation::CHECKED_OUT)->count(),
                'ses_pending' => $in()->where('status', Reservation::CHECKED_IN)->where('ses_status', '!=', 'sent')->count(),
                'balance_in_house' => number_format(
                    $in()->where('status', Reservation::CHECKED_IN)->get(['total', 'extras', 'paid'])
                        ->sum(fn ($r) => max(0, (float) $r->total + (float) $r->extras - (float) $r->paid)),
                    2, '.', ''),
            ],
            'arrivals' => $arrivals,
            'departures' => $departures,
            'in_house' => $inHouse,
            'units' => $units->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'type' => $u->unitType->name,
                'property' => $u->property->name, 'housekeeping_status' => $u->housekeeping_status,
            ]),
        ]);
    }

    public function planning(Request $request, PlanningQuery $planning): Response
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'in:14,21,30'],
        ]);
        $days = (int) ($data['days'] ?? 21);

        return Inertia::render('Planning', [
            'today' => now()->toDateString(),
            'days' => $days,
            ...$planning->get($this->access->scopeIds($request), $data['from'] ?? now()->subDays(2)->toDateString(), $days),
        ]);
    }

    /** Cambia el alojamiento seleccionado ('all' = vista conjunta de los que puede ver). */
    public function selectProperty(Request $request): RedirectResponse
    {
        $value = $request->validate(['property' => ['required', 'string']])['property'];
        if ($value === 'all') {
            $request->session()->forget(PropertyAccess::SESSION_KEY);
        } else {
            $this->access->assert($request->user(), $value);
            $request->session()->put(PropertyAccess::SESSION_KEY, $value);
        }

        return back();
    }

    /** Detalle para el panel lateral (JSON). Sin datos de documentos: esos solo en el check-in. */
    public function show(Reservation $reservation): JsonResponse
    {
        $reservation->load([
            'unit:id,name,unit_type_id', 'unit.unitType:id,name,capacity', 'property:id,name,legal_entity_id',
            'guests:id,reservation_id,first_name,last_name,document_type,nationality,is_holder',
            'charges.author:id,name', 'charges.voider:id,name', 'invoice', 'property.legalEntity:id,name,tax_id',
        ]);
        $pend = app(\App\Modules\Invoicing\Invoicing::class)->pending($reservation);

        return response()->json([
            ...$reservation->toArray(),
            'charges' => $reservation->charges->map(fn (Charge $c) => [
                'id' => $c->id,
                'category' => $c->category,
                'concept' => $c->concept,
                'quantity' => $c->quantity,
                'unit_price' => $c->unit_price,
                'amount' => $c->amount,
                'vat_rate' => $c->vat_rate,
                'service_date' => $c->service_date->toDateString(),
                'author' => $c->author?->name,
                'voided_at' => $c->voided_at?->toIso8601String(),
                'voided_by' => $c->voider?->name,
                'void_reason' => $c->void_reason,
                'invoice_id' => $c->invoice_id,
            ]),
            'nights' => $reservation->nights(),
            // Avisos al canal (Booking.com) y cambios hechos aquí que hay que repetir en la OTA.
            'ota' => app(\App\Modules\Channels\BookingActions::class)->forUi($reservation),
            // Comunicaciones de la reserva a SES.Hospedajes (altas y anulaciones), la última primero.
            'ses_bookings' => \App\Modules\Ses\Models\SesCommunication::where('reservation_id', $reservation->id)
                ->latest()->limit(6)->get()
                ->map(fn ($c) => [
                    'id' => $c->id,
                    'operation' => $c->operation,
                    'status' => $c->status,
                    'reference' => $c->reference,
                    'error' => $c->error,
                    'voided' => (bool) $c->voided_at,
                    'at' => ($c->sent_at ?? $c->created_at)->toIso8601String(),
                ]),
            // Ficha de cliente: marcas, preferencias, notas internas y estancias (en los alojamientos que ve).
            'customer' => ($c = $reservation->customer) ? [
                ...$c->toSummary(), 'preferences' => $c->preferences, 'notes' => $c->notes,
                'stays' => app(\App\Modules\Customers\Customers::class)->stats([$c->id], request()->user()->all_properties ? null : $this->access->allowedIds(request()->user()))[$c->id]['stays'] ?? 0,
            ] : null,
            // Grupo al que pertenece (varias habitaciones, un pagador).
            'group' => $reservation->group_id ? (($g = \App\Modules\Groups\Models\ReservationGroup::withCount('activeReservations as rooms')->find($reservation->group_id))
                ? ['id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'rooms' => $g->rooms] : null) : null,
            // Catálogo del alojamiento para los cargos rápidos, con la cantidad que toca a esta estancia.
            'products' => \App\Modules\Products\Models\Product::active()->where('property_id', $reservation->property_id)->orderBy('sort')->orderBy('name')->get()
                ->map(fn ($p) => [...$p->toPublic(), 'quantity' => $p->quantityForReservation($reservation)]),
            // Plan de tarifa y precio de cada noche tal como se calculó.
            'rate_plan' => $reservation->ratePlan?->name,
            'nightly' => $reservation->nightly,
            // Cobros de la reserva, uno por movimiento.
            'payments' => \App\Modules\Reservations\Models\Payment::with('user:id,name')->where('reservation_id', $reservation->id)->orderBy('paid_at')->get()
                ->map(fn ($p) => ['id' => $p->id, 'amount' => (string) $p->amount, 'method' => $p->method, 'method_label' => __(\App\Modules\Reservations\Models\Payment::METHODS[$p->method] ?? $p->method), 'note' => $p->note, 'user' => $p->user?->name, 'paid_at' => $p->paid_at->toIso8601String()]),
            // Emails al huésped enviados (y los que fallaron).
            // Emails del huésped recibidos en el buzón del alojamiento.
            'received' => \App\Modules\Mail\Models\MailMessage::where('reservation_id', $reservation->id)->where('direction', 'in')->latest('received_at')->limit(20)->get()
                ->map(fn ($m) => ['id' => $m->id, 'subject' => $m->subject, 'body' => mb_substr((string) $m->body, 0, 3000), 'at' => $m->received_at->toIso8601String(), 'from' => $m->from_email]),
            'emails' => \App\Modules\GuestEmails\Models\GuestEmailLog::with('user:id,name')->where('reservation_id', $reservation->id)->orderByDesc('created_at')->get()
                ->map(fn ($l) => [...$l->only('id', 'kind', 'manual', 'to', 'subject', 'status', 'error'), 'user' => $l->user?->name, 'at' => $l->created_at->toIso8601String()]),
            // WhatsApp al huésped: conversación y lo que se puede enviar.
            'whatsapp' => WhatsAppController::forReservation($reservation),
            'balance' => $this->desk->balance($reservation),
            'folio_open' => in_array($reservation->status, Folio::OPEN, true) && ! $reservation->invoice_id,
            'invoice' => $reservation->invoice?->only('id', 'number', 'type', 'total', 'status'),
            // Cobros con tarjeta: cuenta de la sociedad del alojamiento y pagos de la reserva.
            'payment_account' => ($acct = app(\App\Modules\Payments\GuestPayments::class)->accountFor($reservation))
                ? ['provider' => $acct->provider, 'summary' => $acct->summary()] : null,
            'card_payments' => \App\Modules\Payments\Models\GuestPayment::where('reservation_id', $reservation->id)->orderByDesc('created_at')->get()
                ->map(fn ($p) => [
                    ...$p->only('id', 'kind', 'amount', 'captured_amount', 'refunded_amount', 'status', 'provider', 'failure_message', 'save_card'),
                    'with_saved_card' => (bool) $p->saved_card_id,
                    'status_label' => __(\App\Modules\Payments\Models\GuestPayment::STATUS[$p->status] ?? $p->status),
                    'refundable' => $p->status === 'paid' ? $p->netCollected() : '0.00',
                    'created_at' => $p->created_at->toIso8601String(),
                ]),
            // Tarjetas que el huésped dejó guardadas para cargos de la estancia.
            'saved_cards' => app(\App\Modules\Payments\GuestPayments::class)->savedCards($reservation)->map(fn ($c) => [
                'id' => $c->id,
                'label' => $c->label(),
                'expires' => $c->exp_month ? sprintf('%02d/%02d', $c->exp_month, $c->exp_year % 100) : null,
                'blocked' => app(\App\Modules\Payments\GuestPayments::class)->savedCardBlocked($c, $reservation),
                'created_at' => $c->created_at->toIso8601String(),
            ]),
            'invoices' => \App\Modules\Invoicing\Models\Invoice::where('reservation_id', $reservation->id)
                ->orderBy('created_at')->get(['id', 'number', 'type', 'total', 'status', 'issue_date']),
            // Dividir la cuenta: lo que ya está en una factura y lo que queda.
            'stay_invoice_id' => $reservation->stay_invoice_id,
            // Tasa turística: lo que saldría ahora (estimación) y si ya está en la ficha.
            'tourist_tax' => ($tt = app(\App\Modules\TouristTax\TouristTax::class)->calculate($reservation)) ? $tt + ['charged' => (bool) app(\App\Modules\TouristTax\TouristTax::class)->charge($reservation)] : null,
            'pending_total' => number_format(($pend['stay'] ? (float) $reservation->total : 0) + (float) $pend['charges']->sum('amount'), 2, '.', ''),
            'can_invoice' => ! $reservation->invoice_id && ($pend['stay'] || $pend['charges']->isNotEmpty())
                && in_array($reservation->status, [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT], true)
                && (bool) $reservation->property->legalEntity?->tax_id,
        ]);
    }

    public function addCharge(Request $request, Reservation $reservation, Folio $folio): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(Charge::CATEGORIES))],
            'concept' => ['required', 'string', 'max:120'],
            'quantity' => ['required', 'numeric', 'min:0.01', 'max:999'],
            'unit_price' => ['required', 'numeric', 'min:0.01', 'max:10000'],
            'service_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $c = $folio->addCharge($reservation, $data, $request->user()->id);

        return back()->with('success', __('Cargo añadido: :concept · :amount', ['concept' => $c->concept, 'amount' => \App\Support\Money::format($c->amount)]));
    }

    /** Cargo rápido de un producto del catálogo (cantidad opcional: si no, la de la estancia). */
    public function addProduct(Request $request, Reservation $reservation, Folio $folio): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'uuid'],
            'quantity' => ['nullable', 'numeric', 'min:0.01', 'max:999'],
        ]);
        $product = \App\Modules\Products\Models\Product::active()->where('property_id', $reservation->property_id)->find($data['product_id'])
            ?? throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => __('Ese producto no está en el catálogo del alojamiento.')]);

        $c = $folio->addProduct($reservation, $product, isset($data['quantity']) ? (float) $data['quantity'] : null, $request->user()->id);

        return back()->with('success', __('Cargo añadido: :concept · :amount', ['concept' => $c->concept, 'amount' => \App\Support\Money::format($c->amount)]));
    }

    public function voidCharge(Request $request, Charge $charge, Folio $folio): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [
            'reason.required' => 'Indica el motivo de la anulación.',
        ]);

        $c = $folio->voidCharge($charge, $data['reason'], $request->user()->id);

        return back()->with('success', __('Cargo anulado: :concept.', ['concept' => $c->concept]));
    }

    public function store(Request $request, CreateReservation $action): RedirectResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'holder_name' => ['required', 'string', 'max:120'],
            'holder_email' => ['nullable', 'email'],
            'holder_phone' => ['nullable', 'string', 'max:32'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'channel' => ['required', 'in:direct,booking,airbnb,expedia,other'],
            'locale' => ['nullable', 'in:es,en'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'rate_plan_id' => ['nullable', 'uuid'],
            'override_restrictions' => ['sometimes', 'nullable', 'boolean'],
            // Cliente elegido en el buscador (si no, se reconoce por email o teléfono).
            'customer_id' => ['nullable', 'uuid'],
        ]);
        $data['override_restrictions'] = $request->boolean('override_restrictions');
        // Solo en unidades de sus alojamientos (una unidad ajena responde 404).
        $this->access->assert($request->user(), Unit::whereKey($data['unit_id'])->value('property_id'));

        $r = $action->handle($data);

        return back()->with('success', __('Reserva :code creada para :holder_name.', ['code' => $r->code, 'holder_name' => $r->holder_name]))->with('opened', $r->id);
    }

    public function move(Request $request, Reservation $reservation, MoveReservation $action): RedirectResponse
    {
        $data = $request->validate([
            'unit_id' => ['required', 'uuid'],
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'undo' => ['nullable', 'boolean'],
        ]);
        $before = $reservation->only('unit_id', 'arrival', 'departure');
        $r = $action->handle($reservation, $data['unit_id'], $data['arrival'], $data['departure']);

        if ($request->boolean('undo')) {
            return back()->with('success', __('Cambio deshecho.'));
        }

        return back()->with('success', __(':holder: :from – :to en :unit · :total', ['holder' => $r->holder_name, 'from' => $r->arrival->format('d/m'), 'to' => $r->departure->format('d/m'), 'unit' => $r->unit->name, 'total' => \App\Support\Money::format($r->total)]))
            ->with('undo', [
                'id' => $r->id,
                'unit_id' => $before['unit_id'],
                'arrival' => $before['arrival']->toDateString(),
                'departure' => $before['departure']->toDateString(),
            ]);
    }

    public function checkIn(Request $request, Reservation $reservation): RedirectResponse
    {
        $data = $request->validate([
            ...FrontDesk::guestRules(),
            'signed' => ['accepted'],
            'payment' => ['required', 'in:card,cash,later'],
        ], [
            'signed.accepted' => 'Falta la firma del titular.',
        ]);

        if ($errors = FrontDesk::guestErrors($data['guests'], $reservation->arrival->toDateString())) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
        $balance = $this->desk->balance($reservation);
        $amount = $data['payment'] === 'later' || bccomp($balance, '0', 2) <= 0 ? null : $balance;
        $r = $this->desk->checkIn($reservation, $data['guests'], $amount, $data['payment'] === 'card' ? 'card' : 'cash');

        return back()->with('success', __(':holder_name está en casa.', ['holder_name' => $r->holder_name]))->with('checked_in', $r->id);
    }

    /**
     * Datos completos de los huéspedes (descifrados) para revisarlos en el
     * check-in de recepción. Solo personal autenticado del cliente.
     */
    public function guests(Reservation $reservation): JsonResponse
    {
        return response()->json($reservation->guests()->orderByDesc('is_holder')->get()->map(fn ($g) => [
            'first_name' => $g->first_name,
            'last_name' => $g->last_name,
            'document_type' => $g->document_type,
            'document_number' => $g->document_number,
            'nationality' => $g->nationality,
            'birth_date' => $g->birth_date,
            'document_issued_at' => $g->document_issued_at?->toDateString() ?? '',
            'sex' => $g->sex ?? 'X',
            'second_last_name' => $g->second_last_name ?? '',
            'document_support' => $g->document_support ?? '',
            'address' => $g->address ?? '',
            'postal_code' => $g->postal_code ?? '',
            'country' => $g->country ?? '',
            'municipality_code' => $g->municipality_code ?? '',
            'municipality_name' => $g->municipality_name ?? '',
            'phone' => $g->phone ?? '',
            'email' => $g->email ?? '',
            'kinship' => $g->kinship ?? '',
        ]));
    }

    /**
     * Reenvía el parte de viajeros a SES.Hospedajes tras un rechazo o con
     * datos que faltaban. Si llegan huéspedes, sustituyen a los registrados.
     */
    public function resendTravellerReport(Request $request, Reservation $reservation): RedirectResponse
    {
        if (! in_array($reservation->status, [Reservation::CHECKED_IN, Reservation::CHECKED_OUT], true)) {
            return back()->with('error', __('El parte se envía al hacer el check-in.'));
        }
        if (in_array($reservation->ses_status, ['sent', 'submitted'], true)) {
            return back()->with('error', __('El parte ya está enviado.'));
        }

        if ($request->has('guests')) {
            $data = $request->validate(FrontDesk::guestRules());
            if ($errors = FrontDesk::guestErrors($data['guests'], $reservation->arrival->toDateString())) {
                throw \Illuminate\Validation\ValidationException::withMessages($errors);
            }
            $this->desk->storeGuests($reservation, $data['guests']);
        }

        $reservation->forceFill(['ses_status' => 'queued', 'ses_error' => null, 'ses_lot' => null])->save();
        \App\Modules\Reservations\Jobs\SendTravellerReport::dispatch($reservation->id);
        $reservation->refresh();

        // Con una cola real el job aún no ha corrido: se dice en qué punto está.
        return match ($reservation->ses_status) {
            'failed' => back()->with('error', __('El parte sigue sin poder enviarse: :error', ['error' => $reservation->ses_error])),
            'sent' => back()->with('success', __('Parte de viajeros enviado a SES.Hospedajes.')),
            'submitted' => back()->with('success', __('Parte enviado a SES.Hospedajes; falta la respuesta del Ministerio.')),
            default => back()->with('success', __('Parte en cola de envío a SES.Hospedajes.')),
        };
    }

    /** Reintenta una comunicación de la reserva a SES.Hospedajes que falló. */
    public function retrySesBooking(Reservation $reservation, string $communication, \App\Modules\Ses\BookingReports $reports): RedirectResponse
    {
        $c = \App\Modules\Ses\Models\SesCommunication::where('reservation_id', $reservation->id)->findOrFail($communication);
        if ($c->status !== 'failed') {
            return back()->with('error', __('Esa comunicación no está pendiente de reintentar.'));
        }
        $reports->retry($c);

        return match ($c->refresh()->status) {
            'failed' => back()->with('error', __('Sigue sin poder comunicarse: :error', ['error' => $c->error])),
            'sent' => back()->with('success', __('Reserva comunicada a SES.Hospedajes.')),
            default => back()->with('success', __('Comunicación en cola de envío a SES.Hospedajes.')),
        };
    }

    /** Genera el enlace de check-in online y, si se pide, lo envía por email al titular. */
    public function checkinLink(Request $request, Reservation $reservation, OnlineCheckin $online): RedirectResponse
    {
        $url = $online->issueLink($reservation);

        if ($request->boolean('send')) {
            $online->sendLink($reservation, $url);

            return back()->with('success', __('Enlace de check-in enviado a :holder_email.', ['holder_email' => $reservation->holder_email]))->with('checkin_link', $url);
        }

        return back()->with('success', __('Enlace generado. Los enlaces anteriores de esta reserva dejan de funcionar.'))->with('checkin_link', $url);
    }

    public function checkOut(Reservation $reservation): RedirectResponse
    {
        $r = $this->desk->checkOut($reservation);

        return back()->with('success', __('Salida de :holder_name. :name pasa a limpieza.', ['holder_name' => $r->holder_name, 'name' => $r->unit->name]));
    }

    public function pay(Request $request, Reservation $reservation): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:100000'],
            'method' => ['nullable', 'in:'.implode(',', \App\Modules\Reservations\Models\Payment::MANUAL)],
        ]);
        $this->desk->pay($reservation, number_format((float) $data['amount'], 2, '.', ''), $data['method'] ?? 'cash');

        return back()->with('success', __('Cobro registrado.'));
    }

    public function cancel(Reservation $reservation): RedirectResponse
    {
        $r = $this->desk->cancel($reservation);

        return back()->with('success', __('Reserva :code cancelada.', ['code' => $r->code]));
    }

    /**
     * Tablero de limpieza: estado de cada unidad y si hoy hay salida o llegada.
     * Sin nombres ni datos de huéspedes (el personal de limpieza no los necesita).
     */
    public function housekeepingBoard(Request $request): Response
    {
        $today = now()->toDateString();
        $ids = $this->access->scopeIds($request);
        $active = Reservation::whereIn('property_id', $ids)->whereIn('status', [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT])
            ->where('arrival', '<=', $today)->where('departure', '>=', $today)
            ->get(['unit_id', 'arrival', 'departure', 'status']);

        // Último cambio de cada unidad (quién y cuándo).
        $last = HousekeepingLog::whereIn('property_id', $ids)->where('created_at', '>=', now()->subDays(30))->orderByDesc('created_at')->limit(2000)
            ->get(['unit_id', 'to_status', 'source', 'user_name', 'created_at'])->unique('unit_id')->keyBy('unit_id');

        // Registro del día elegido.
        $day = $request->date('date')?->toDateString() ?? $today;
        $log = HousekeepingLog::with('unit:id,name')->whereIn('property_id', $ids)
            ->whereBetween('created_at', [$day.' 00:00:00', $day.' 23:59:59'])
            ->orderByDesc('created_at')->limit(500)->get()
            ->map(fn (HousekeepingLog $l) => [
                'id' => $l->id,
                'at' => $l->created_at->toIso8601String(),
                'unit' => $l->unit?->name,
                'property_id' => $l->property_id,
                'from' => $l->from_status,
                'to' => $l->to_status,
                'source' => $l->source,
                'user' => $l->user_name,
            ]);

        $units = Unit::with('property:id,name', 'unitType:id,name')->whereIn('property_id', $ids)->orderBy('property_id')->orderBy('sort')->get()
            ->map(function (Unit $u) use ($active, $today, $last) {
                $mine = $active->where('unit_id', $u->id);
                $l = $last->get($u->id);

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'type' => $u->unitType->name,
                    'property' => $u->property->name,
                    'housekeeping_status' => $u->housekeeping_status,
                    'departure_today' => $mine->contains(fn ($r) => $r->departure->toDateString() === $today),
                    'arrival_today' => $mine->contains(fn ($r) => $r->arrival->toDateString() === $today && $r->status === Reservation::CONFIRMED),
                    'occupied' => $mine->contains(fn ($r) => $r->status === Reservation::CHECKED_IN && $r->departure->toDateString() > $today),
                    'last_change' => $l ? ['at' => $l->created_at->toIso8601String(), 'user' => $l->user_name, 'source' => $l->source] : null,
                ];
            });

        return Inertia::render('Housekeeping', ['today' => $today, 'day' => $day, 'units' => $units, 'log' => $log]);
    }

    public function housekeeping(Request $request, Unit $unit): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:clean,dirty,inspect']]);
        app(Housekeeping::class)->set($unit, $data['status'], $request->user());

        return back();
    }
}
