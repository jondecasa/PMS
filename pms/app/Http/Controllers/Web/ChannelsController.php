<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Channels\BookingImporter;
use App\Modules\Channels\ChannelError;
use App\Modules\Channels\ChannelManager;
use App\Modules\Channels\Channex\SimulatedChannex;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\ChannelEvent;
use App\Modules\Channels\Models\ChannelMapping;
use App\Modules\Channels\Models\ChannelPending;
use App\Modules\Channels\SalesChannels;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Configuración → Canales: conexión con Channex, correspondencias, envíos y registro. */
class ChannelsController extends Controller
{
    public function __construct(private ChannelManager $manager) {}

    /** Datos de la pestaña (prop diferida de Configuración). */
    public static function data(): array
    {
        $simulated = app(ChannelManager::class)->api()->simulated();

        return [
            'simulated' => $simulated,
            'webhook_url' => url('/directory/webhooks/channex'),
            'properties' => Property::orderBy('name')->get()->map(function (Property $p) {
                $conn = ChannelConnection::where('property_id', $p->id)->first();
                $maps = ChannelMapping::where('property_id', $p->id)->get();
                // Las tipologías son de la cuenta: aquí, las que tienen unidades en este alojamiento.
                $units = \App\Modules\Properties\Models\Unit::where('property_id', $p->id)->get()->countBy('unit_type_id');
                $types = UnitType::whereIn('id', $units->keys())->orderBy('name')->get();
                $plans = RatePlan::where('property_id', $p->id)->orderByDesc('is_default')->orderBy('sort')->orderBy('name')->get();

                $rows = [];
                foreach ($types as $type) {
                    $room = $maps->first(fn ($m) => $m->kind === ChannelMapping::ROOM && $m->unit_type_id === $type->id);
                    $rows[] = ['kind' => 'room', 'unit_type_id' => $type->id, 'unit_type' => $type->name, 'units' => $units[$type->id], 'rate_plan_id' => null, 'rate_plan' => null, 'active' => true, 'channex_id' => $room?->channex_id, 'tariff' => 'base', 'tariff_label' => null];
                    foreach (\App\Modules\Rates\Tariffs::forChannelManager($p->id) as $tariff) {
                        foreach ($plans->isEmpty() ? [null] : $plans as $plan) {
                            $rate = $maps->first(fn ($m) => $m->kind === ChannelMapping::RATE && $m->unit_type_id === $type->id && $m->rate_plan_id === $plan?->id && ($m->tariff ?? 'base') === $tariff);
                            $rows[] = ['kind' => 'rate', 'unit_type_id' => $type->id, 'unit_type' => $type->name, 'units' => $units[$type->id], 'rate_plan_id' => $plan?->id, 'rate_plan' => $plan?->name, 'active' => $plan?->active ?? true, 'channex_id' => $rate?->channex_id,
                                'tariff' => $tariff, 'tariff_label' => isset(\App\Modules\Rates\Tariffs::CHANNELS[$tariff]) ? __(\App\Modules\Rates\Tariffs::CHANNELS[$tariff]) : null];
                        }
                    }
                }

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'connection' => $conn ? [
                        'channex_property_id' => $conn->channex_property_id,
                        'active' => $conn->active,
                        'last_push_at' => $conn->last_push_at?->toIso8601String(),
                        'last_pull_at' => $conn->last_pull_at?->toIso8601String(),
                        'last_error' => $conn->last_error,
                        'pending' => ChannelPending::where('property_id', $p->id)->count(),
                    ] : null,
                    'rows' => $rows,
                    'sales' => app(SalesChannels::class)->summary($p),
                    'to_fix' => app(\App\Modules\Channels\BookingActions::class)->pending([$p->id]),
                    'events' => ChannelEvent::where('property_id', $p->id)->latest('updated_at')->orderByDesc('id')->limit(40)->get()->map(fn (ChannelEvent $e) => [
                        'id' => $e->id,
                        'at' => $e->updated_at->toIso8601String(),
                        'direction' => $e->direction,
                        'kind' => $e->kind,
                        'status' => $e->status,
                        'message' => $e->message,
                        'attempts' => $e->attempts,
                        'reservation_id' => $e->reservation_id,
                    ]),
                ];
            }),
        ];
    }

    public function connect(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate(['channex_property_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/']]);

        return $this->attempt(function () use ($property, $data) {
            $conn = $this->manager->connect($property, $data['channex_property_id'] ?? null);
            $this->manager->pushPending($conn);

            return __(':name conectado a Channex.', ['name' => $property->name]);
        });
    }

    public function disconnect(Property $property): RedirectResponse
    {
        $this->manager->disconnect($this->connection($property));

        return back()->with('success', __(':name desconectado de Channex. Las reservas ya importadas se quedan.', ['name' => $property->name]));
    }

    public function toggle(Request $request, Property $property): RedirectResponse
    {
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        $conn = $this->connection($property);
        $conn->update(['active' => (bool) $active]);
        if ($active) {
            $this->manager->touchAll($property->id); // lo cambiado mientras estaba en pausa
        }

        return back()->with('success', $active ? __('Sincronización reanudada.') : __('Sincronización en pausa: no se envía ni se recibe nada.'));
    }

    public function structure(Property $property): RedirectResponse
    {
        return $this->attempt(function () use ($property) {
            $created = $this->manager->syncStructure($this->connection($property));

            return $created['rooms'] + $created['rates']
                ? __('Creados en Channex :rooms room types y :rates rate plans.', $created)
                : __('No faltaba nada por crear en Channex.');
        });
    }

    public function mapping(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in([ChannelMapping::ROOM, ChannelMapping::RATE])],
            'unit_type_id' => ['required', 'uuid', function ($a, $v, $fail) use ($property) {
                \App\Modules\Properties\Models\Unit::where('property_id', $property->id)->where('unit_type_id', $v)->exists() || $fail(__('No existe.'));
            }],
            'rate_plan_id' => ['nullable', 'uuid', function ($a, $v, $fail) use ($property) {
                RatePlan::where('property_id', $property->id)->whereKey($v)->exists() || $fail(__('No existe.'));
            }],
            'channex_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'tariff' => ['nullable', Rule::in(\App\Modules\Rates\Tariffs::all())],
        ]);
        $this->manager->setMapping($this->connection($property), $data['kind'], $data['unit_type_id'], $data['rate_plan_id'] ?? null, $data['channex_id'] ?? null, $data['tariff'] ?? 'base');

        return back()->with('success', __('Correspondencia guardada.'));
    }

    public function push(Property $property): RedirectResponse
    {
        $conn = $this->connection($property);
        $this->manager->pushAll($conn);
        $conn->refresh();

        return $conn->last_error && ChannelPending::where('property_id', $property->id)->exists()
            ? back()->with('error', $conn->last_error)
            : back()->with('success', __('Disponibilidad y precios de los próximos :n días enviados.', ['n' => ChannelManager::horizon()]));
    }

    public function pull(Property $property, BookingImporter $importer): RedirectResponse
    {
        $r = $importer->pull($this->connection($property));

        return $r['failed']
            ? back()->with('error', __(':ok reservas procesadas y :failed con error: mira el registro.', $r))
            : back()->with('success', trans_choice('{0} No había reservas nuevas.|{1} 1 reserva procesada.|[2,*] :count reservas procesadas.', $r['ok']));
    }

    /** Solo en modo simulado: una reserva (o cancelación) de prueba como si llegase de una OTA. */
    public function simulate(Request $request, Property $property, BookingImporter $importer): RedirectResponse
    {
        $api = $this->manager->api();
        abort_unless($api instanceof SimulatedChannex, 404);
        $data = $request->validate(['action' => ['required', Rule::in(['new', 'cancel'])], 'ota' => ['nullable', Rule::in(['Booking.com', 'Airbnb', 'Expedia'])]]);
        $conn = $this->connection($property);

        if ($data['action'] === 'cancel') {
            $r = Reservation::where('property_id', $property->id)->whereNotNull('channel_booking_id')
                ->where('status', Reservation::CONFIRMED)->latest()->first();
            if (! $r) {
                return back()->with('error', __('No hay ninguna reserva confirmada de Channex que cancelar.'));
            }
            $api->enqueue($conn->channex_property_id, $this->revision(Str::before($r->channel_booking_id, ':'), 'cancelled', $r->channel === 'airbnb' ? 'Airbnb' : ($r->channel === 'expedia' ? 'Expedia' : 'Booking.com'),
                $r->channel_ref, $r->arrival->toDateString(), $r->departure->toDateString(), $r->holder_name, [], (string) $r->total));
        } else {
            $room = ChannelMapping::where('property_id', $property->id)->where('kind', ChannelMapping::ROOM)->inRandomOrder()->first();
            if (! $room) {
                return back()->with('error', __('Primero crea en Channex las tipologías (o indica sus correspondencias).'));
            }
            $rate = ChannelMapping::where('property_id', $property->id)->where('kind', ChannelMapping::RATE)->where('unit_type_id', $room->unit_type_id)->first();
            // Fechas con hueco, para que la prueba entre (el overbooking se prueba llenando el hotel).
            $nights = random_int(1, 4);
            $from = CarbonImmutable::today()->addDays(2);
            $avail = app(\App\Modules\Channels\Ari::class)->availability($property, $from->toDateString(), $from->addDays(60)->toDateString())[$room->unit_type_id] ?? [];
            $options = collect(range(0, 60 - $nights))->filter(fn ($i) => collect(range($i, $i + $nights - 1))
                ->every(fn ($j) => ($avail[$from->addDays($j)->toDateString()] ?? 0) > 0))->values();
            $arrival = $from->addDays($options->isEmpty() ? random_int(0, 40) : $options->random());
            $ota = $data['ota'] ?? collect(['Booking.com', 'Airbnb', 'Expedia'])->random();
            $names = ['Lucía Fernández', 'Marco Rossi', 'Emma Schmidt', 'James Walker', 'Sophie Martin', 'Javier Ortega', 'Anna Kowalska'];
            $total = number_format(random_int(80, 160) * $nights, 2, '.', '');
            $api->enqueue($conn->channex_property_id, $this->revision((string) Str::uuid(), 'new', $ota, strtoupper(Str::random(10)),
                $arrival->toDateString(), $arrival->addDays($nights)->toDateString(), collect($names)->random(),
                ['room_type_id' => $room->channex_id, 'rate_plan_id' => $rate?->channex_id], $total));
        }
        $r = $importer->pull($conn);
        $this->manager->pushPending($conn);

        return $r['failed']
            ? back()->with('error', __('La reserva simulada no ha podido entrar: mira el registro.'))
            : back()->with('success', $data['action'] === 'cancel' ? __('Cancelación simulada recibida.') : __('Reserva simulada recibida: ya está en el planning.'));
    }

    private function revision(string $bookingId, string $status, string $ota, ?string $code, string $arrival, string $departure, string $name, array $room, string $amount): array
    {
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');

        return [
            'booking_id' => $bookingId, 'status' => $status, 'ota' => $ota, 'ota_code' => $code,
            'arrival' => $arrival, 'departure' => $departure, 'amount' => $amount, 'currency' => 'EUR', 'notes' => null,
            'payment_collect' => $ota === 'Booking.com' ? 'property' : 'ota',
            'locale' => in_array($first, ['Lucía', 'Javier'], true) ? 'es' : 'en',
            'customer' => ['name' => trim("$first $last"), 'email' => Str::slug($first).'@example.com', 'phone' => null],
            'rooms' => $room ? [$room + ['arrival' => $arrival, 'departure' => $departure, 'adults' => 2, 'children' => 0, 'amount' => $amount]] : [],
        ];
    }

    /**
     * Conectar un canal de venta. Con Channex de verdad devuelve su página de
     * conexión (se abre dentro del PMS); en modo simulado basta el id en la OTA.
     */
    public function salesConnect(Request $request, Property $property, string $code, SalesChannels $sales): RedirectResponse
    {
        $label = SalesChannels::LIST[$code]['label'];
        try {
            if ($sales->simulated() && $code === 'google') {
                $sales->connectSimulated($property, $code, 'Channex');

                return back()->with('success', __('Google Hotel Ads conectado: Google tarda al menos una semana en publicar el alojamiento.'));
            }
            if ($sales->simulated()) {
                $id = $request->validate(['external_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/']], [
                    'external_id.required' => __('Indica el id del alojamiento en :ota.', ['ota' => $label]),
                ])['external_id'];
                $sales->connectSimulated($property, $code, $id);

                return back()->with('success', __(':ota conectado: sus reservas entran solas en el planning y recibe tus precios y disponibilidad.', ['ota' => $label]));
            }
            $url = $sales->connectUrl($property, $code, (string) $request->user()->name, app()->getLocale());
        } catch (ChannelError $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('channel_iframe', ['code' => $code, 'label' => $label, 'url' => $url]);
    }

    /** Al cerrar la página de Channex: se trae el estado de cada canal. */
    public function salesRefresh(Property $property, SalesChannels $sales): RedirectResponse
    {
        return $this->attempt(fn () => trans_choice('{0} Ningún canal de venta conectado todavía.|{1} 1 canal de venta conectado.|[2,*] :count canales de venta conectados.', $sales->refresh($property)));
    }

    public function salesDisconnect(Property $property, string $code, SalesChannels $sales): RedirectResponse
    {
        return $this->attempt(function () use ($property, $code, $sales) {
            $sales->disconnect($property, $code);

            return __(':ota desconectado: ya no recibe precios ni disponibilidad. Las reservas ya importadas se quedan.', ['ota' => SalesChannels::LIST[$code]['label']]);
        });
    }

    private function connection(Property $property): ChannelConnection
    {
        return ChannelConnection::where('property_id', $property->id)->firstOrFail();
    }

    private function attempt(callable $fn): RedirectResponse
    {
        try {
            return back()->with('success', $fn());
        } catch (ChannelError $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
