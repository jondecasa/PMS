<?php

namespace App\Modules\Properties\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tipología de unidad (doble, suite, apartamento 4 pax...). Catálogo común a
 * toda la cuenta: la misma tipología sirve para varios alojamientos.
 *
 * @property int $capacity
 * @property string $base_rate  precio por noche por defecto de sus unidades
 */
class UnitType extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['capacity' => 'integer', 'base_rate' => 'decimal:2', 'included_guests' => 'integer', 'extra_adult' => 'decimal:2', 'extra_child' => 'decimal:2'];

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }
}
