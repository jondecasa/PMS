<?php

namespace App\Modules\BookingEngine;

use App\Modules\BookingEngine\Models\PromoCode;
use App\Modules\Payments\GuestPayments;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Products\Models\Product;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\RateEngine;
use App\Modules\Reservations\Actions\Folio;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Motor de reservas de la web del alojamiento.
 *
 *  1. Búsqueda: por fechas y personas, las tipologías con alguna unidad libre,
 *     con el precio de la más barata (tarifa por defecto, temporadas y
 *     restricciones incluidas).
 *  2. Reserva: se coge una unidad libre y la reserva nace «pendiente de pago»,
 *     guardando la unidad HOLD_MINUTES mientras el huésped paga.
 *  3. Pago: al confirmarlo la pasarela, la reserva pasa a confirmada y el
 *     huésped recibe un email con los datos.
 *  4. Si no paga a tiempo, `booking:expire` la cancela y libera la unidad.
 */
class BookingEngine
{
    public const HOLD_MINUTES = 30;
    public const MAX_NIGHTS = 30;
    public const MAX_DAYS_AHEAD = 540;

    public function __construct(private RateEngine $rates, private CreateReservation $create, private GuestPayments $payments, private Folio $folio) {}

    /**
     * Extras del catálogo que se ofrecen al reservar (activos y marcados «en la web»).
     *
     * @return \Illuminate\Support\Collection<int, Product>
     */
    public function extras(Property $p)
    {
        return Product::active()->where('online', true)->where('property_id', $p->id)->orderBy('sort')->orderBy('name')->get();
    }

    /** Alojamiento con el motor activo, por su dirección pública. */
    public function property(string $slug): ?Property
    {
        return Property::where('booking_slug', $slug)->where('booking_enabled', true)->first();
    }

    /** Hoy en la zona horaria del alojamiento. */
    public function today(Property $p): string
    {
        return CarbonImmutable::now($p->timezone ?: config('app.timezone'))->toDateString();
    }

    /** Fechas y personas válidas para buscar; lanza ValidationException con el motivo. */
    public function assertStay(Property $p, string $arrival, string $departure, int $adults, int $children): void
    {
        $today = $this->today($p);
        $nights = (int) CarbonImmutable::parse($arrival)->diffInDays(CarbonImmutable::parse($departure), false);
        $error = match (true) {
            $arrival < $today => __('La llegada no puede ser anterior a hoy.'),
            $nights < 1 => __('La salida tiene que ser posterior a la llegada.'),
            $nights > self::MAX_NIGHTS => __('Para estancias de más de :n noches, contacta con el alojamiento.', ['n' => self::MAX_NIGHTS]),
            $arrival > CarbonImmutable::parse($today)->addDays(self::MAX_DAYS_AHEAD)->toDateString() => __('Aún no se puede reservar para esas fechas.'),
            $adults < 1 => __('Tiene que haber al menos un adulto.'),
            $adults + $children > 20 => __('Para grupos, contacta con el alojamiento.'),
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['arrival' => $error]);
        }
    }

    /**
     * Fotos de una tipología en el alojamiento: las de sus unidades, en el
     * orden de las unidades y, dentro de cada una, el suyo. Como mucho 12.
     *
     * @return array<int, array<string, mixed>>
     */
    public function photos(Property $p, string $typeId): array
    {
        return \App\Modules\Properties\Models\UnitPhoto::query()
            ->join('units', 'units.id', '=', 'unit_photos.unit_id')
            ->where('units.property_id', $p->id)->where('units.unit_type_id', $typeId)
            ->orderBy('units.sort')->orderBy('units.name')->orderBy('unit_photos.sort')
            ->select('unit_photos.*')->limit(12)->get()
            ->map->toPublic()->all();
    }

    /**
     * Planes que se venden en la web: los activos marcados «en la web». Si el
     * alojamiento no tiene planes, uno sin plan (null); si tiene pero ninguno
     * va a la web, el de por defecto.
     *
     * @return array<int, RatePlan|null>
     */
    public function plans(Property $p): array
    {
        $all = $this->rates->plans($p->id);
        if ($all->isEmpty()) {
            return [null];
        }
        $online = $all->where('online', true)->values();

        return $online->isNotEmpty() ? $online->all() : [$all->first()];
    }

    /** Código promocional válido para la estancia; si no vale, ValidationException con el motivo. */
    public function promo(Property $p, ?string $code, string $arrival, string $departure): ?PromoCode
    {
        $code = PromoCode::normalize($code);
        if ($code === '') {
            return null;
        }
        $promo = PromoCode::where('property_id', $p->id)->where('code', $code)->first();
        $nights = (int) CarbonImmutable::parse($arrival)->diffInDays(CarbonImmutable::parse($departure));
        $reason = $promo ? $promo->rejects($arrival, $departure, $nights) : __('El código promocional :code no existe.', ['code' => $code]);
        if ($reason) {
            throw ValidationException::withMessages(['promo_code' => $reason]);
        }

        return $promo;
    }

    /** ¿Tiene el alojamiento algún código activo? (para enseñar el campo en el buscador). */
    public function hasPromos(Property $p): bool
    {
        return PromoCode::where('property_id', $p->id)->where('active', true)->exists();
    }

    /**
     * Condiciones de cancelación de un plan para una llegada:
     * no reembolsable, gratis, gratis hasta una fecha o ya fuera de plazo.
     *
     * @return array{type: string, until: string|null}
     */
    public function cancellation(Property $p, ?RatePlan $plan, string $arrival): array
    {
        if ($plan && ! $plan->refundable) {
            return ['type' => 'non_refundable', 'until' => null];
        }
        if (! $plan || $plan->cancel_days === null) {
            return ['type' => 'free', 'until' => null];
        }
        $until = CarbonImmutable::parse($arrival)->subDays($plan->cancel_days)->toDateString();

        return $until < $this->today($p) ? ['type' => 'late', 'until' => null] : ['type' => 'free_until', 'until' => $until];
    }

    /**
     * Tipologías con alguna unidad libre y, en cada una, el precio con cada plan
     * que se vende en la web (con el código promocional aplicado). Las que no
     * cumplen una restricción salen igualmente, con el motivo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(Property $p, string $arrival, string $departure, int $adults, int $children, ?PromoCode $promo = null): array
    {
        $this->assertStay($p, $arrival, $departure, $adults, $children);
        $plans = $this->plans($p);
        $default = $plans[0];
        $nights = (int) CarbonImmutable::parse($arrival)->diffInDays(CarbonImmutable::parse($departure));

        $offers = [];
        foreach ($this->freeUnits($p, $arrival, $departure, $adults + $children)->groupBy('unit_type_id') as $typeId => $units) {
            // La unidad más barata de la tipología (con el plan principal) es la que se cotiza.
            $unit = $units->sortBy(fn (Unit $u) => (float) $this->rates->quote($u, $arrival, $departure, $adults, $children, $default, 'web')['total'])->first();
            $type = $unit->unitType;
            $violations = [];
            $rates = [];
            foreach ($plans as $plan) {
                $quote = $this->rates->quote($unit, $arrival, $departure, $adults, $children, $plan, 'web');
                $violations = $violations ?: $quote['violations'];
                $total = $promo ? $promo->apply($quote['total']) : $quote['total'];
                $rates[] = [
                    'plan_id' => $plan?->id,
                    'name' => $plan?->name ?? __('Tarifa estándar'),
                    'description' => $plan?->description,
                    'board' => $plan?->board ?? 'none',
                    'cancellation' => $this->cancellation($p, $plan, $arrival),
                    'total' => $total,
                    'before' => $promo ? $quote['total'] : null,
                    'nightly' => number_format((float) $total / $nights, 2, '.', ''),
                    'deposit' => $this->deposit($p, $total, $plan),
                ];
            }
            usort($rates, fn ($a, $b) => (float) $a['total'] <=> (float) $b['total']);
            $offers[] = [
                'unit_type_id' => $typeId,
                'name' => $type->name,
                'description' => $type->description,
                'capacity' => $type->capacity,
                'size_m2' => $type->size_m2,
                'amenities' => array_values(array_intersect(array_keys(UnitType::AMENITIES), $type->amenities ?? [])),
                'available' => $units->count(),
                'from_nightly' => $rates[0]['nightly'],
                'total' => $rates[0]['total'],
                'nightly' => $rates[0]['nightly'],
                'deposit' => $rates[0]['deposit'],
                'rates' => $rates,
                'violations' => $violations,
                'photos' => $this->photos($p, $typeId),
            ];
        }

        return collect($offers)->sortBy([fn ($a, $b) => (bool) $a['violations'] <=> (bool) $b['violations'], fn ($a, $b) => (float) $a['total'] <=> (float) $b['total']])->values()->all();
    }

    /**
     * Lo que se paga al reservar: el % del alojamiento sobre el total (mínimo
     * 0,50 €). Con un plan no reembolsable, el total.
     */
    public function deposit(Property $p, string $total, ?RatePlan $plan = null): string
    {
        $percent = $plan && ! $plan->refundable ? 100 : max(1, min(100, $p->booking_deposit_percent ?? 100));
        $amount = round((float) $total * $percent / 100, 2);

        return number_format(min((float) $total, max(0.5, $amount)), 2, '.', '');
    }

    /** ¿Puede cobrar el alojamiento? Sin cuenta de cobro activa no se reserva online. */
    public function payable(Property $p): bool
    {
        return (bool) $this->payments->accountFor(new Reservation(['property_id' => $p->id]));
    }

    /**
     * Crea la reserva pendiente de pago y su enlace de pago.
     *
     * @param  array{unit_type_id: string, arrival: string, departure: string, adults: int, children: int, holder_name: string, holder_email: string, holder_phone?: ?string, notes?: ?string, extras?: array<int, string>, quantities?: array<string, int>, rate_plan_id?: ?string, promo_code?: ?string}  $data
     * @return array{0: Reservation, 1: GuestPayment, 2: string} reserva, pago y token del enlace
     */
    public function book(Property $p, array $data): array
    {
        $this->assertStay($p, $data['arrival'], $data['departure'], $data['adults'], $data['children']);
        if (! $this->payable($p) || app(\App\Modules\Billing\BillingStanding::class)->blocked()) {
            throw new UnitNotAvailable(__('Este alojamiento no acepta reservas online ahora mismo.'));
        }
        // Lista negra: sin dar el motivo, se le remite al alojamiento.
        if (app(\App\Modules\Customers\Customers::class)->blocked($data['holder_email'], $data['holder_phone'] ?? null)) {
            throw new UnitNotAvailable(__('No podemos confirmar esta reserva online. Contacta directamente con el alojamiento.'));
        }
        $units =$this->freeUnits($p, $data['arrival'], $data['departure'], $data['adults'] + $data['children'])
            ->where('unit_type_id', $data['unit_type_id']);
        // Solo un plan de los que se venden en la web; sin elegir, el principal.
        $plans = collect($this->plans($p));
        $plan = empty($data['rate_plan_id']) ? $plans->first() : ($plans->first(fn ($x) => $x?->id === $data['rate_plan_id'])
            ?? throw ValidationException::withMessages(['rate_plan_id' => __('Esa tarifa ya no está disponible. Vuelve a buscar.')]));
        $promo = $this->promo($p, $data['promo_code'] ?? null, $data['arrival'], $data['departure']);
        // Socio del club de fidelización: el % de su nivel si es mejor que el del código.
        $member = app(\App\Modules\Loyalty\Loyalty::class)->memberDiscount($data['holder_email'], $data['holder_phone'] ?? null);
        if ($member && $promo && (float) $promo->percent >= (float) $member->discount_percent) {
            $member = null;
        }
        // Solo extras del catálogo de este alojamiento que se venden en la web; lo demás se ignora.
        $extras = $this->extras($p)->whereIn('id', array_values($data['extras'] ?? []))->values();
        // La más barata primero; si otra persona la acaba de coger, la siguiente.
        $units = $units->sortBy(fn (Unit $u) => (float) $this->rates->quote($u, $data['arrival'], $data['departure'], $data['adults'], $data['children'], $plan, 'web')['total']);

        foreach ($units as $unit) {
            try {
                return $this->create->guardOverlap(fn () => DB::transaction(function () use ($p, $unit, $data, $extras, $plan, $promo, $member) {
                    $hold = now()->addMinutes(self::HOLD_MINUTES);
                    $r = $this->create->handle([
                        'unit_id' => $unit->id,
                        'arrival' => $data['arrival'],
                        'departure' => $data['departure'],
                        'adults' => $data['adults'],
                        'children' => $data['children'],
                        'holder_name' => $data['holder_name'],
                        'holder_email' => strtolower($data['holder_email']),
                        'holder_phone' => $data['holder_phone'] ?? null,
                        'notes' => $data['notes'] ?? null,
                        'channel' => 'web',
                        'channel_ref' => $data['source'] ?? null, // p. ej. «Google»
                        'status' => Reservation::PENDING,
                        'hold_expires_at' => $hold,
                        'locale' => app()->getLocale(),
                        'rate_plan_id' => $plan?->id,
                        'discount_percent' => $member ? (float) $member->discount_percent : ($promo ? (float) $promo->percent : null),
                        'promo_code' => $member ? null : $promo?->code,
                        'loyalty_level' => $member?->name,
                    ]);
                    if (! $member) {
                        $promo?->increment('uses');
                    }
                    if ($extras->isNotEmpty()) {
                        $this->folio->addBookingExtras($r, $extras, $data['quantities'] ?? []);
                    }
                    // El % de pago al reservar va sobre la estancia y los extras.
                    $total = number_format((float) $r->total + (float) $r->extras, 2, '.', '');
                    [$payment, $token] = $this->payments->createLink($r, $this->deposit($p, $total, $plan), 'charge', null);
                    $payment->forceFill(['expires_at' => $hold, 'description' => __('Reserva :code en :property', ['code' => $r->code, 'property' => $p->name])])->save();

                    return [$r, $payment, $token];
                }));
            } catch (UnitNotAvailable) {
                // Ocupada entre la búsqueda y la reserva: se prueba la siguiente.
            }
        }

        throw new UnitNotAvailable(__('Lo sentimos: ya no queda disponibilidad de este tipo para esas fechas.'));
    }

    /**
     * El huésped ha pagado: la reserva pendiente pasa a confirmada y se le envía
     * el email. Si el pago llega tarde (la reserva ya se canceló) se recupera si
     * la unidad sigue libre; si no, se devuelve el pago.
     */
    public function paid(Reservation $r, GuestPayment $payment): void
    {
        if ($r->channel !== 'web' || ! in_array($r->status, [Reservation::PENDING, Reservation::CANCELLED], true)) {
            return;
        }
        if ($r->status === Reservation::CANCELLED) {
            $clash = Reservation::overlapping($r->unit_id, $r->arrival->toDateString(), $r->departure->toDateString())->whereKeyNot($r->id)->exists();
            if ($clash) {
                DB::afterCommit(fn () => $this->refundLate($payment));

                return;
            }
        }
        $r->forceFill(['status' => Reservation::CONFIRMED, 'hold_expires_at' => null])->save();
        DB::afterCommit(fn () => $this->sendConfirmation($r->fresh(['property', 'unit.unitType'])));
    }

    public function sendConfirmation(Reservation $r): void
    {
        if (! $r->holder_email) {
            return;
        }
        try {
            app(\App\Modules\Mail\PropertyMailer::class)->send($r->property_id, $r->holder_email, new BookingConfirmedMail($r), $r->locale ?: config('app.locale'));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Cancela las reservas web que no se pagaron a tiempo y caduca su enlace.
     *
     * @return int reservas canceladas
     */
    public function expire(): int
    {
        $n = 0;
        Reservation::where('status', Reservation::PENDING)->where('hold_expires_at', '<', now())->get()
            ->each(function (Reservation $r) use (&$n) {
                DB::transaction(function () use ($r, &$n) {
                    $r = Reservation::lockForUpdate()->find($r->id);
                    if ($r?->status !== Reservation::PENDING) {
                        return; // se pagó mientras tanto
                    }
                    $r->forceFill(['status' => Reservation::CANCELLED, 'notes' => trim(($r->notes ? $r->notes."\n" : '').__('Cancelada sola: no se pagó a tiempo en la web.'))])->save();
                    GuestPayment::where('reservation_id', $r->id)->where('status', 'pending')->update(['status' => 'expired']);
                    $n++;
                });
            });

        return $n;
    }

    /** Unidades del alojamiento que admiten esas personas y están libres esas fechas. */
    private function freeUnits(Property $p, string $arrival, string $departure, int $guests)
    {
        $busy = Reservation::where('property_id', $p->id)->whereIn('status', Reservation::OCCUPYING)
            ->where('arrival', '<', $departure)->where('departure', '>', $arrival)->pluck('unit_id');

        return Unit::with('unitType', 'property')->where('property_id', $p->id)->where('maintenance', false)
            ->whereNotIn('id', $busy)->orderBy('sort')->get()
            ->filter(fn (Unit $u) => $u->unitType && $u->unitType->capacity >= $guests)->values();
    }

    private function refundLate(GuestPayment $payment): void
    {
        try {
            $this->payments->refund($payment->fresh(), (string) $payment->amount);
        } catch (\Throwable $e) {
            report($e); // queda cobrado en una reserva cancelada: se ve en la ficha para devolverlo a mano
        }
    }
}
