<?php

namespace App\Modules\Reservations\Models;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitType;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Precio de una noche en el calendario de tarifas: tipología × alojamiento × fecha.
 *
 * @property string $property_id
 * @property string $unit_type_id
 * @property \Carbon\Carbon $date
 * @property string $price
 */
class DailyRate extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['date' => 'date:Y-m-d', 'price' => 'decimal:2'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unitType(): BelongsTo
    {
        return $this->belongsTo(UnitType::class);
    }
}
