<?php

namespace App\Modules\Groups;

use App\Modules\Customers\Customers;
use App\Modules\Groups\Models\ReservationGroup;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Rates\RateEngine;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reservas de grupo. Se crean todas las habitaciones a la vez o ninguna; el
 * cobro al grupo se reparte entre las habitaciones con saldo pendiente y la
 * factura del grupo (Invoicing::issueForGroup) las recoge todas.
 */
class Groups
{
    public const MAX_ROOMS = 60;

    public function __construct(private CreateReservation $create, private Customers $customers, private FrontDesk $desk, private RateEngine $rates) {}

    /**
     * Unidades libres del alojamiento en esas fechas, con el precio de cada una.
     *
     * @return array<int, array<string, mixed>>
     */
    public function available(Property $p, string $arrival, string $departure, int $adults): array
    {
        $busy = Reservation::where('property_id', $p->id)->whereIn('status', Reservation::OCCUPYING)
            ->where('arrival', '<', $departure)->where('departure', '>', $arrival)->pluck('unit_id');
        $plan = $this->rates->resolvePlan($p->id, null);

        return Unit::with('unitType')->where('property_id', $p->id)->where('maintenance', false)->whereNotIn('id', $busy)
            ->orderBy('sort')->orderBy('name')->get()
            ->map(function (Unit $u) use ($arrival, $departure, $adults, $plan) {
                $pax = min(max(1, $adults), $u->unitType->capacity);

                return [
                    'id' => $u->id, 'name' => $u->name, 'type' => $u->unitType->name, 'capacity' => $u->unitType->capacity,
                    'adults' => $pax, 'total' => $this->rates->quote($u, $arrival, $departure, $pax, 0, $plan)['total'],
                ];
            })->values()->all();
    }

    /**
     * Crea el grupo y sus habitaciones (todas o ninguna).
     *
     * @param  array{property_id: string, name: string, arrival: string, departure: string, contact_name: string, contact_email?: ?string, contact_phone?: ?string, channel?: string, rate_plan_id?: ?string, notes?: ?string, locale?: ?string, override_restrictions?: bool, rooms: array<int, array{unit_id: string, adults: int, children?: int, guest_name?: ?string}>}  $data
     */
    public function create(array $data): ReservationGroup
    {
        return DB::transaction(function () use ($data) {
            $payer = $this->customers->findOrCreate($data['contact_name'], $data['contact_email'] ?? null, $data['contact_phone'] ?? null);
            $group = ReservationGroup::create([
                'property_id' => $data['property_id'],
                'code' => $this->newCode(),
                'name' => trim($data['name']),
                'customer_id' => $payer->id,
                'contact_name' => trim($data['contact_name']),
                'contact_email' => $data['contact_email'] ?? null,
                'contact_phone' => $data['contact_phone'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            foreach (array_values($data['rooms']) as $i => $room) {
                $this->createRoom($group, $data, $room, $i + 1, count($data['rooms']));
            }

            return $group;
        });
    }

    /** Añade una habitación a un grupo que ya existe, con sus mismas fechas. */
    public function addRoom(ReservationGroup $group, array $room): Reservation
    {
        $first = $group->activeReservations()->orderBy('created_at')->first()
            ?? throw new UnitNotAvailable(__('El grupo no tiene habitaciones activas.'));

        return DB::transaction(fn () => $this->createRoom($group, [
            'arrival' => $first->arrival->toDateString(), 'departure' => $first->departure->toDateString(),
            'channel' => $first->channel, 'rate_plan_id' => $first->rate_plan_id, 'locale' => $first->locale, 'override_restrictions' => true,
        ], $room, $group->reservations()->count() + 1, null));
    }

    private function createRoom(ReservationGroup $group, array $data, array $room, int $n, ?int $of): Reservation
    {
        $unit = Unit::find($room['unit_id']);
        if (! $unit || $unit->property_id !== $group->property_id) {
            throw new UnitNotAvailable(__('Todas las habitaciones del grupo tienen que ser del mismo alojamiento.'));
        }
        $guest = trim((string) ($room['guest_name'] ?? ''));
        $r = $this->create->handle([
            'unit_id' => $unit->id,
            'arrival' => $data['arrival'],
            'departure' => $data['departure'],
            // Sin nombre en la rooming list: el del grupo y el número de habitación.
            'holder_name' => $guest !== '' ? $guest : ($of ? "{$group->name} · {$n}/{$of}" : "{$group->name} · {$n}"),
            'holder_email' => $group->contact_email,
            'holder_phone' => $group->contact_phone,
            'adults' => (int) $room['adults'],
            'children' => (int) ($room['children'] ?? 0),
            'channel' => $data['channel'] ?? 'direct',
            'rate_plan_id' => $data['rate_plan_id'] ?? null,
            'notes' => $n === 1 ? ($data['notes'] ?? null) : null,
            'locale' => $data['locale'] ?? null,
            'override_restrictions' => (bool) ($data['override_restrictions'] ?? false),
            // Todas las habitaciones van a la ficha de quien paga.
            'customer_id' => $group->customer_id,
        ]);
        $r->forceFill(['group_id' => $group->id])->save();

        return $r;
    }

    /**
     * Rooming list: el nombre del huésped de cada habitación.
     *
     * @param  array<string, string>  $names  id de reserva => nombre
     */
    public function rooming(ReservationGroup $group, array $names): int
    {
        $n = 0;
        foreach ($group->reservations()->whereIn('id', array_keys($names))->get() as $r) {
            $name = trim($names[$r->id]);
            if ($name !== '' && $name !== $r->holder_name) {
                $r->forceFill(['holder_name' => mb_substr($name, 0, 160)])->save();
                $n++;
            }
        }

        return $n;
    }

    /** @return array{total: string, paid: string, pending: string, rooms: int} */
    public function summary(ReservationGroup $group): array
    {
        $rooms = $group->activeReservations()->get();
        $total = $rooms->reduce(fn ($s, Reservation $r) => bcadd($s, bcadd((string) $r->total, (string) $r->extras, 2), 2), '0.00');
        $paid = $rooms->reduce(fn ($s, Reservation $r) => bcadd($s, (string) $r->paid, 2), '0.00');

        return ['total' => $total, 'paid' => $paid, 'pending' => bcsub($total, $paid, 2), 'rooms' => $rooms->count()];
    }

    /**
     * Cobro al grupo: se reparte entre las habitaciones con saldo pendiente,
     * por orden; lo que sobre va a la primera. Un cobro por habitación en la caja.
     *
     * @return Collection<int, Reservation> habitaciones que han recibido parte
     */
    public function pay(ReservationGroup $group, string $amount, string $method): Collection
    {
        return DB::transaction(function () use ($group, $amount, $method) {
            $rooms = $group->activeReservations()->with('unit')->lockForUpdate()->get()->sortBy(fn ($r) => [$r->unit?->sort, $r->unit?->name])->values();
            if ($rooms->isEmpty()) {
                throw new UnitNotAvailable(__('El grupo no tiene habitaciones activas.'));
            }
            $left = $amount;
            $paid = collect();
            $note = __('Cobro al grupo :code', ['code' => $group->code]);
            foreach ($rooms as $r) {
                $due = $this->desk->balance($r);
                if (bccomp($left, '0', 2) <= 0 || bccomp($due, '0', 2) <= 0) {
                    continue;
                }
                $part = bccomp($left, $due, 2) < 0 ? $left : $due;
                $this->desk->pay($r, $part, $method, null, $note);
                $left = bcsub($left, $part, 2);
                $paid->push($r);
            }
            if (bccomp($left, '0', 2) > 0) {
                $this->desk->pay($rooms[0], $left, $method, null, $note);
                $paid->push($rooms[0]);
            }

            return $paid->unique('id')->values();
        });
    }

    /** Cancela las habitaciones confirmadas del grupo (las que ya están en casa o salieron, no). */
    public function cancel(ReservationGroup $group): int
    {
        return DB::transaction(function () use ($group) {
            $n = 0;
            foreach ($group->reservations()->where('status', Reservation::CONFIRMED)->lockForUpdate()->get() as $r) {
                $this->desk->cancel($r);
                $n++;
            }

            return $n;
        });
    }

    private function newCode(): string
    {
        do {
            $code = 'G-'.Str::upper(Str::random(6));
        } while (ReservationGroup::where('code', $code)->exists());

        return $code;
    }
}
