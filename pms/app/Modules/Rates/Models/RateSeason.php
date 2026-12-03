<?php

namespace App\Modules\Rates\Models;

use App\Modules\Properties\Models\UnitType;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Temporada o fechas con precio propio y/o restricciones. Las fechas son de
 * noches: del starts_on al ends_on, ambos incluidos.
 *
 * @property string $property_id
 * @property string|null $unit_type_id
 * @property \Carbon\CarbonImmutable $starts_on
 * @property \Carbon\CarbonImmutable $ends_on
 * @property string|null $price
 * @property string|null $percent
 * @property int|null $min_stay
 * @property bool $closed_to_arrival
 * @property bool $closed_to_departure
 */
class RateSeason extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = [
        'starts_on' => 'immutable_date',
        'ends_on' => 'immutable_date',
        'price' => 'decimal:2',
        'percent' => 'decimal:2',
        'min_stay' => 'integer',
        'closed_to_arrival' => 'boolean',
        'closed_to_departure' => 'boolean',
    ];

    public function unitType(): BelongsTo
    {
        return $this->belongsTo(UnitType::class);
    }

    public function covers(string $date): bool
    {
        return $this->starts_on->toDateString() <= $date && $date <= $this->ends_on->toDateString();
    }

    public function appliesTo(?string $unitTypeId): bool
    {
        return $this->unit_type_id === null || $this->unit_type_id === $unitTypeId;
    }

    /** Días que abarca: entre dos que coinciden manda la más concreta. */
    public function length(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }
}
