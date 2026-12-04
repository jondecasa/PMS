<?php

namespace App\Modules\TouristTax;

use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tasa turística (impuesto sobre estancias turísticas) por comunidad.
 *
 * Cada alojamiento elige su comunidad, que trae sus reglas (tope de noches,
 * edad exenta, reducciones) y pone el importe por persona y noche de su
 * categoría. La tasa va a la ficha como un cargo propio, no sujeto a IVA:
 *
 *  - se calcula al hacer el check-in (con la edad de los huéspedes
 *    registrados) y se recalcula al facturar, en la salida o a mano;
 *  - mientras no esté facturada se ajusta sola (si cambian fechas o
 *    huéspedes, o se cancela la reserva); facturada, queda fija;
 *  - el cargo guarda el detalle del cálculo para el informe de liquidación.
 */
class TouristTax
{
    public const CATEGORY = 'tasa_turistica';

    /**
     * Reglas de cada comunidad. El importe por persona y noche depende de la
     * categoría del establecimiento y cambia con los años: lo pone el dueño.
     *
     * @var array<string, array{label: string, max_nights: int|null, exempt_under: int, long_from: int|null, long_percent: int, low_months: array<int, int>, low_percent: int, concept: string}>
     */
    public const REGIONS = [
        'cataluna' => ['label' => 'Cataluña (IEET)', 'max_nights' => 7, 'exempt_under' => 17, 'long_from' => null, 'long_percent' => 0, 'low_months' => [], 'low_percent' => 0, 'concept' => 'Impuesto sobre las estancias en establecimientos turísticos'],
        'baleares' => ['label' => 'Illes Balears (ITS)', 'max_nights' => null, 'exempt_under' => 16, 'long_from' => 9, 'long_percent' => 50, 'low_months' => [11, 12, 1, 2, 3, 4], 'low_percent' => 75, 'concept' => 'Impuesto sobre estancias turísticas'],
        'galicia' => ['label' => 'Galicia (impuesto municipal)', 'max_nights' => 5, 'exempt_under' => 18, 'long_from' => null, 'long_percent' => 0, 'low_months' => [], 'low_percent' => 0, 'concept' => 'Impuesto sobre estancias turísticas'],
        'otra' => ['label' => 'Otra (reglas a mano)', 'max_nights' => null, 'exempt_under' => 0, 'long_from' => null, 'long_percent' => 0, 'low_months' => [], 'low_percent' => 0, 'concept' => 'Tasa turística'],
    ];

    public const DEFAULTS = ['enabled' => false, 'region' => 'cataluna', 'rate' => '0.00', 'max_nights' => 7, 'exempt_under' => 17, 'long_from' => null, 'long_percent' => 0, 'low_months' => [], 'low_percent' => 0, 'concept' => 'Impuesto sobre las estancias en establecimientos turísticos'];

    /** @return array<string, mixed> */
    public static function settings(Property $p): array
    {
        return array_merge(self::DEFAULTS, $p->tourist_tax ?? []);
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'region' => ['required', 'in:'.implode(',', array_keys(self::REGIONS))],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_nights' => ['nullable', 'integer', 'min:1', 'max:365'],
            'exempt_under' => ['required', 'integer', 'min:0', 'max:30'],
            'long_from' => ['nullable', 'integer', 'min:2', 'max:365'],
            'long_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'low_months' => ['array'],
            'low_months.*' => ['integer', 'between:1,12'],
            'low_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'concept' => ['required', 'string', 'max:100'],
        ];
    }

    /**
     * Lo que debe la reserva, o null si el alojamiento no cobra tasa.
     *
     * @return array{persons: int, exempt: int, nights: int, taxable_nights: int, stays: int, rate: string, amount: string, source: string}|null
     */
    public function calculate(Reservation $r): ?array
    {
        // Las reglas, del alojamiento entero (la reserva puede traerlo con pocas columnas).
        $s = self::settings(Property::findOrFail($r->property_id));
        if (! $s['enabled']) {
            return null;
        }

        [$persons, $exempt, $source] = $this->persons($r, (int) $s['exempt_under']);
        $nights = $r->nights();
        $taxable = $s['max_nights'] ? min($nights, (int) $s['max_nights']) : $nights;
        $low = array_map('intval', $s['low_months'] ?? []);
        $total = 0.0;
        for ($i = 1; $i <= $taxable; $i++) {
            $factor = 1.0;
            if ($s['long_from'] && $i >= (int) $s['long_from']) {
                $factor *= 1 - (int) $s['long_percent'] / 100;
            }
            if ($low && in_array((int) $r->arrival->copy()->addDays($i - 1)->format('n'), $low, true)) {
                $factor *= 1 - (int) $s['low_percent'] / 100;
            }
            $total += (float) $s['rate'] * $persons * $factor;
        }

        return [
            'persons' => $persons, 'exempt' => $exempt, 'nights' => $nights, 'taxable_nights' => $taxable,
            'stays' => $persons * $taxable, 'rate' => number_format((float) $s['rate'], 2, '.', ''),
            'amount' => number_format(round($total, 2), 2, '.', ''), 'source' => $source,
        ];
    }

    /**
     * Personas que pagan: con los huéspedes registrados, por su edad el día
     * de llegada; si no, los adultos de la reserva (los niños, exentos).
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function persons(Reservation $r, int $exemptUnder): array
    {
        $guests = $r->guests()->get();
        if ($guests->isNotEmpty()) {
            $exempt = $guests->filter(function ($g) use ($r, $exemptUnder) {
                try {
                    return $exemptUnder > 0 && $g->birth_date && CarbonImmutable::parse($g->birth_date)->diffInYears($r->arrival) < $exemptUnder;
                } catch (\Throwable) {
                    return false;
                }
            })->count();

            return [$guests->count() - $exempt, $exempt, 'guests'];
        }
        $children = (int) $r->children;

        return $exemptUnder > 0 ? [(int) $r->adults, $children, 'booking'] : [(int) $r->adults + $children, 0, 'booking'];
    }

    /** Cargo vigente de la tasa en la ficha. */
    public function charge(Reservation $r): ?Charge
    {
        return Charge::where('reservation_id', $r->id)->where('category', self::CATEGORY)->active()->latest('created_at')->first();
    }

    /**
     * Pone la tasa de la ficha al día: la crea, la cambia (anula la anterior
     * y apunta la nueva) o la quita si ya no toca. Facturada no se toca.
     */
    public function sync(Reservation $r, ?int $userId = null): ?Charge
    {
        return DB::transaction(function () use ($r, $userId) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            $current = $this->charge($r);
            if ($current?->invoice_id || $r->invoice_id) {
                return $current;
            }
            $open = in_array($r->status, [Reservation::PENDING, Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT], true);
            $calc = $open ? $this->calculate($r) : null;
            if ($calc && bccomp($calc['amount'], '0', 2) <= 0) {
                $calc = null;
            }
            if ($current && $calc && bccomp((string) $current->amount, $calc['amount'], 2) === 0 && ($current->tax_detail['stays'] ?? null) === $calc['stays']) {
                return $current;
            }
            if ($current) {
                $current->forceFill(['voided_at' => now(), 'voided_by' => $userId, 'void_reason' => $calc ? 'Recalculada' : 'Ya no corresponde'])->save();
            }
            $new = null;
            if ($calc) {
                $s = self::settings(Property::findOrFail($r->property_id));
                $new = $r->charges()->create([
                    'category' => self::CATEGORY,
                    'concept' => mb_substr(sprintf('%s · %d %s × %d %s', $s['concept'], $calc['persons'], $calc['persons'] === 1 ? 'persona' : 'personas', $calc['taxable_nights'], $calc['taxable_nights'] === 1 ? 'noche' : 'noches'), 0, 120),
                    'quantity' => '1.00', 'unit_price' => $calc['amount'], 'amount' => $calc['amount'], 'vat_rate' => '0.00',
                    'service_date' => $r->arrival->toDateString(), 'created_by' => $userId, 'tax_detail' => $calc,
                ]);
            }
            $sum = Charge::where('reservation_id', $r->id)->active()->sum('amount');
            $r->forceFill(['extras' => number_format((float) $sum, 2, '.', '')])->save();

            return $new;
        });
    }
}
