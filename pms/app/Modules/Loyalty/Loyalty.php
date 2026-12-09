<?php

namespace App\Modules\Loyalty;

use App\Modules\Customers\Customers;
use App\Modules\Customers\Models\Customer;
use App\Modules\Loyalty\Models\LoyaltyClub;
use App\Modules\Loyalty\Models\LoyaltyLevel;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Club de fidelización: el propietario monta los niveles a su gusto (cuántos,
 * con qué reglas y con qué ventajas) y aquí se decide en cuál está cada
 * cliente. Cuentan las estancias terminadas (salida hecha) en el periodo del
 * club, en todos los alojamientos; un grupo cuenta como una estancia.
 *
 * - Se recalcula al hacer la salida de una reserva y cada noche (caducan las
 *   estancias que salen del periodo).
 * - Un cliente con el nivel fijado a mano (o sacado del club) no se toca.
 * - Su ventaja en el motor de reservas: el % de su nivel, si es mejor que el
 *   del código promocional.
 */
class Loyalty
{
    public function club(): LoyaltyClub
    {
        return LoyaltyClub::first() ?? new LoyaltyClub(['enabled' => false, 'name' => __('Club de clientes'), 'period_months' => null, 'show_in_booking' => true]);
    }

    public function enabled(): bool
    {
        return (bool) LoyaltyClub::where('enabled', true)->exists();
    }

    /** Niveles de menor a mayor. @return Collection<int, LoyaltyLevel> */
    public function levels(): Collection
    {
        return LoyaltyLevel::orderBy('sort')->orderBy('min_stays')->orderBy('min_spent')->get();
    }

    /**
     * Estancias terminadas, noches y gasto de cada cliente en el periodo del club.
     *
     * @param  array<int, string>|null  $customerIds  null = todos
     * @return array<string, array{stays: int, nights: int, spent: string}>
     */
    public function stats(?array $customerIds = null): array
    {
        $months = $this->club()->period_months;
        $nights = DB::connection()->getDriverName() === 'pgsql' ? '(departure - arrival)' : 'CAST(julianday(departure) - julianday(arrival) AS INTEGER)';

        return Reservation::query()
            ->whereNotNull('customer_id')
            ->when($customerIds !== null, fn ($q) => $q->whereIn('customer_id', $customerIds))
            ->where('status', Reservation::CHECKED_OUT)
            ->when($months, fn ($q) => $q->where('departure', '>=', today()->subMonths($months)->toDateString()))
            ->groupBy('customer_id')
            ->selectRaw("customer_id, count(distinct coalesce(group_id, id)) as stays, sum({$nights}) as nights, sum(total + extras) as spent")
            ->get()
            ->mapWithKeys(fn ($row) => [$row->customer_id => ['stays' => (int) $row->stays, 'nights' => (int) $row->nights, 'spent' => number_format((float) $row->spent, 2, '.', '')]])
            ->all();
    }

    public static function emptyStats(): array
    {
        return ['stays' => 0, 'nights' => 0, 'spent' => '0.00'];
    }

    /** El nivel más alto cuyas reglas cumple (o ninguno). */
    public function levelFor(array $stats, ?Collection $levels = null): ?LoyaltyLevel
    {
        return ($levels ?? $this->levels())->reverse()->first(fn (LoyaltyLevel $l) => $l->qualifies($stats));
    }

    /**
     * Pone a cada cliente (o solo a los indicados) en su nivel. Con el club
     * apagado no se toca nada.
     *
     * @param  array<int, string>|null  $customerIds
     * @return array{up: int, down: int}  cuántos suben y cuántos bajan (o salen)
     */
    public function recalc(?array $customerIds = null): array
    {
        $out = ['up' => 0, 'down' => 0];
        if (! $this->enabled()) {
            return $out;
        }
        $levels = $this->levels();
        $rank = $levels->pluck('id')->flip();
        $stats = $this->stats($customerIds);
        Customer::query()->where('loyalty_locked', false)
            ->when($customerIds !== null, fn ($q) => $q->whereIn('id', $customerIds), fn ($q) => $q->where(fn ($w) => $w->whereIn('id', array_keys($stats))->orWhereNotNull('loyalty_level_id')))
            ->chunkById(500, function ($customers) use ($levels, $rank, $stats, &$out) {
                foreach ($customers as $c) {
                    $level = $this->levelFor($stats[$c->id] ?? self::emptyStats(), $levels);
                    if ($level?->id === $c->loyalty_level_id) {
                        continue;
                    }
                    $up = $level && ($c->loyalty_level_id === null || ($rank[$level->id] ?? 0) > ($rank[$c->loyalty_level_id] ?? -1));
                    $out[$up ? 'up' : 'down']++;
                    $c->forceFill([
                        'loyalty_level_id' => $level?->id,
                        'loyalty_since' => $level ? ($c->loyalty_level_id ? $c->loyalty_since : today()) ?? today() : null,
                    ])->save();
                }
            });

        return $out;
    }

    /**
     * Fija el nivel a mano: un nivel, «fuera del club» (null con bloqueo) o
     * vuelta al automático ($auto).
     */
    public function assign(Customer $c, ?string $levelId, bool $auto): void
    {
        if ($auto) {
            $c->forceFill(['loyalty_locked' => false])->save();
            $this->recalc([$c->id]);

            return;
        }
        $c->forceFill([
            'loyalty_locked' => true,
            'loyalty_level_id' => $levelId,
            'loyalty_since' => $levelId ? ($c->loyalty_since ?? today()) : null,
        ])->save();
    }

    /** Nivel con descuento del cliente que reserva en la web (por email o teléfono). */
    public function memberDiscount(?string $email, ?string $phone): ?LoyaltyLevel
    {
        if (! $this->enabled()) {
            return null;
        }
        $c = app(Customers::class)->match($email, $phone);
        $level = $c?->loyalty_level_id ? LoyaltyLevel::find($c->loyalty_level_id) : null;

        return $level && (float) $level->discount_percent > 0 ? $level : null;
    }

    /**
     * Ficha del cliente: su nivel, cifras del periodo y lo que le falta para el siguiente.
     */
    public function summary(Customer $c): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $levels = $this->levels();
        $stats = $this->stats([$c->id])[$c->id] ?? self::emptyStats();
        $current = $levels->firstWhere('id', $c->loyalty_level_id);
        $next = $levels->first(fn (LoyaltyLevel $l) => ! $l->qualifies($stats) && (! $current || $l->sort > $current->sort || ($l->sort === $current->sort && $levels->search($l) > $levels->search($current))));

        return [
            'level' => $current?->toTag(),
            'locked' => (bool) $c->loyalty_locked,
            'since' => $c->loyalty_since?->toDateString(),
            'benefits' => $current?->benefits,
            'stats' => $stats,
            'next' => $next ? [...$next->toTag(), 'missing' => $next->missing($stats), 'match' => $next->match] : null,
            'period_months' => $this->club()->period_months,
        ];
    }
}
