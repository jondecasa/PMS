<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Models\Customer;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Fichas de cliente. Cada reserva nueva (recepción, web o canal) se enlaza a
 * su cliente: el que se elige en el buscador o, si no, el que tiene el mismo
 * email o, sin email, el mismo teléfono. Si no hay ninguno, se crea.
 * Por nombre no se reconoce: dos «María García» no son la misma persona.
 */
class Customers
{
    /** Estados que cuentan como estancia (las canceladas y no presentados, no). */
    public const STAY_STATUSES = [Reservation::CONFIRMED, Reservation::CHECKED_IN, Reservation::CHECKED_OUT];

    public function match(?string $email, ?string $phone): ?Customer
    {
        if ($email = Customer::normalizeEmail($email)) {
            if ($c = Customer::where('email', $email)->orderBy('created_at')->first()) {
                return $c;
            }
        }
        if ($key = Customer::phoneKey($phone)) {
            return Customer::where('phone_key', $key)->orderBy('created_at')->first();
        }

        return null;
    }

    /** Ficha de un contacto (p. ej. quien paga un grupo): la que se reconozca o una nueva. */
    public function findOrCreate(string $name, ?string $email, ?string $phone): Customer
    {
        return $this->match($email, $phone) ?? Customer::create([
            'name' => mb_substr(trim($name), 0, 160), 'email' => Customer::normalizeEmail($email),
            'phone' => $phone ?: null, 'phone_key' => Customer::phoneKey($phone),
        ]);
    }

    /** Enlaza la reserva a su cliente (lo crea si hace falta) y completa los datos que le falten. */
    public function link(Reservation $r, ?string $customerId = null): Customer
    {
        $customer = ($customerId ? Customer::find($customerId) : null)
            ?? $this->match($r->holder_email, $r->holder_phone)
            ?? new Customer(['name' => mb_substr(trim($r->holder_name), 0, 160)]);

        $email = Customer::normalizeEmail($r->holder_email);
        $customer->fill(array_filter([
            'email' => $customer->email ? null : $email,
            'phone' => $customer->phone ? null : ($r->holder_phone ?: null),
            'phone_key' => $customer->phone_key ? null : Customer::phoneKey($r->holder_phone),
            'locale' => $customer->locale ? null : $r->locale,
        ]))->save();

        $r->forceFill(['customer_id' => $customer->id])->save();

        return $customer;
    }

    /** Cliente en la lista negra con ese email o teléfono (para el motor de reservas). */
    public function blocked(?string $email, ?string $phone): ?Customer
    {
        $c = $this->match($email, $phone);

        return $c?->blocked ? $c : null;
    }

    /**
     * Estancias, noches, gasto y última estancia de cada cliente, solo en los
     * alojamientos indicados (null = todos).
     *
     * @param  array<int, string>  $customerIds
     * @param  array<int, string>|null  $propertyIds
     * @return array<string, array{stays: int, nights: int, spent: string, last_stay: ?string, next_stay: ?string}>
     */
    public function stats(array $customerIds, ?array $propertyIds): array
    {
        if (! $customerIds) {
            return [];
        }
        $nights = DB::connection()->getDriverName() === 'pgsql' ? '(departure - arrival)' : 'CAST(julianday(departure) - julianday(arrival) AS INTEGER)';
        $today = today()->toDateString();

        return Reservation::query()
            ->whereIn('customer_id', $customerIds)->whereIn('status', self::STAY_STATUSES)
            ->when($propertyIds !== null, fn (Builder $q) => $q->whereIn('property_id', $propertyIds))
            ->groupBy('customer_id')
            // Un grupo (varias habitaciones) cuenta como una estancia.
            ->selectRaw("customer_id, count(distinct coalesce(group_id, id)) as stays, sum({$nights}) as nights, sum(total + extras) as spent,
                max(case when arrival <= ? then arrival end) as last_stay, min(case when arrival > ? then arrival end) as next_stay", [$today, $today])
            ->get()
            ->mapWithKeys(fn ($row) => [$row->customer_id => [
                'stays' => (int) $row->stays,
                'nights' => (int) $row->nights,
                'spent' => number_format((float) $row->spent, 2, '.', ''),
                'last_stay' => $row->last_stay ? substr((string) $row->last_stay, 0, 10) : null,
                'next_stay' => $row->next_stay ? substr((string) $row->next_stay, 0, 10) : null,
            ]])->all();
    }

    /**
     * Une dos fichas duplicadas: las reservas de $drop pasan a $keep, que se
     * queda con los datos que le falten (y las marcas de cualquiera de las dos).
     */
    public function merge(Customer $keep, Customer $drop): Customer
    {
        if ($keep->is($drop)) {
            return $keep;
        }

        return DB::transaction(function () use ($keep, $drop) {
            Reservation::where('customer_id', $drop->id)->update(['customer_id' => $keep->id]);
            foreach (['email', 'phone', 'phone_key', 'locale', 'country'] as $k) {
                $keep->{$k} = $keep->{$k} ?: $drop->{$k};
            }
            foreach (['preferences', 'notes'] as $k) {
                $keep->{$k} = trim(implode("\n", array_filter([$keep->{$k}, $drop->{$k}]))) ?: null;
            }
            if (! $keep->document_number && $drop->document_number) {
                $keep->forceFill(['document_type' => $drop->document_type, 'document_number' => $drop->document_number]);
            }
            $keep->vip = $keep->vip || $drop->vip;
            if ($drop->blocked && ! $keep->blocked) {
                $keep->forceFill(['blocked' => true, 'blocked_reason' => $drop->blocked_reason, 'blocked_at' => $drop->blocked_at]);
            }
            $keep->save();
            $drop->delete();

            return $keep;
        });
    }

    /** Enlaza las reservas que aún no tienen cliente, de la más antigua a la más reciente. */
    public function backfill(): int
    {
        $n = 0;
        Reservation::whereNull('customer_id')->orderBy('created_at')->each(function (Reservation $r) use (&$n) {
            $this->link($r);
            $n++;
        });

        return $n;
    }
}
