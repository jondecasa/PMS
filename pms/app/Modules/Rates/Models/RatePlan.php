<?php

namespace App\Modules\Rates\Models;

use App\Modules\Properties\Models\Property;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan de tarifa de un alojamiento (estándar, no reembolsable, con desayuno…).
 * Precio de la noche = precio base × (1 + percent/100) + per_guest × personas.
 *
 * @property string $property_id
 * @property string $percent
 * @property string $per_guest
 * @property bool $is_default
 * @property bool $active
 */
class RatePlan extends Model
{
    use BelongsToTenant, HasUuids;

    public const BOARDS = [
        'none' => 'Solo alojamiento',
        'breakfast' => 'Con desayuno',
        'half' => 'Media pensión',
        'full' => 'Pensión completa',
    ];

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = [
        'refundable' => 'boolean',
        'percent' => 'decimal:2',
        'per_guest' => 'decimal:2',
        'is_default' => 'boolean',
        'active' => 'boolean',
        'sort' => 'integer',
        'online' => 'boolean',
        'cancel_days' => 'integer',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
