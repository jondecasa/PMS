<?php

namespace App\Modules\Loyalty\Models;

use App\Modules\Customers\Models\Customer;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Nivel del club (Plata, Oro…): las reglas para entrar —estancias, noches o
 * gasto, basta una o hacen falta todas— y sus ventajas: un % de descuento al
 * reservar en la web y lo que el propietario quiera ofrecer (texto).
 * Sin reglas (todo a 0), entra cualquier cliente con una estancia.
 *
 * @property string $name
 * @property int $sort
 * @property int $min_stays
 * @property int $min_nights
 * @property string $min_spent
 * @property string $match
 * @property string $discount_percent
 */
class LoyaltyLevel extends Model
{
    use BelongsToTenant, HasUuids;

    public const MATCH = ['any' => 'Basta con cumplir una', 'all' => 'Hay que cumplirlas todas'];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['sort' => 'integer', 'min_stays' => 'integer', 'min_nights' => 'integer', 'min_spent' => 'decimal:2', 'discount_percent' => 'decimal:2'];

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'loyalty_level_id');
    }

    /**
     * ¿Cumple las reglas con estas cifras? Las reglas a 0 no cuentan; sin
     * ninguna, basta con haber estado una vez.
     *
     * @param  array{stays: int, nights: int, spent: string|float}  $s
     */
    public function qualifies(array $s): bool
    {
        $checks = array_filter([
            $this->min_stays > 0 ? $s['stays'] >= $this->min_stays : null,
            $this->min_nights > 0 ? $s['nights'] >= $this->min_nights : null,
            (float) $this->min_spent > 0 ? (float) $s['spent'] >= (float) $this->min_spent : null,
        ], fn ($v) => $v !== null);
        if (! $checks) {
            return $s['stays'] >= 1;
        }

        return $this->match === 'all' ? ! in_array(false, $checks, true) : in_array(true, $checks, true);
    }

    /**
     * Lo que le falta para este nivel (para la ficha del cliente).
     *
     * @param  array{stays: int, nights: int, spent: string|float}  $s
     * @return array{stays: int, nights: int, spent: string}
     */
    public function missing(array $s): array
    {
        return [
            'stays' => max(0, $this->min_stays - $s['stays']),
            'nights' => max(0, $this->min_nights - $s['nights']),
            'spent' => number_format(max(0, (float) $this->min_spent - (float) $s['spent']), 2, '.', ''),
        ];
    }

    public function toTag(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'color' => $this->color, 'discount_percent' => $this->discount_percent];
    }
}
