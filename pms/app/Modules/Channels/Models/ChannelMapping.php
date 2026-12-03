<?php

namespace App\Modules\Channels\Models;

use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Correspondencia con Channex: 'room' = tipología ↔ room type;
 * 'rate' = tipología + plan ↔ rate plan (plan null si el alojamiento no tiene planes).
 *
 * @property string $kind
 * @property string $unit_type_id
 * @property string|null $rate_plan_id
 * @property string $channex_id
 */
class ChannelMapping extends Model
{
    use BelongsToTenant, HasUuids;

    public const ROOM = 'room';
    public const RATE = 'rate';

    protected $guarded = ['id', 'tenant_id'];

    public function unitType(): BelongsTo
    {
        return $this->belongsTo(UnitType::class);
    }

    public function ratePlan(): BelongsTo
    {
        return $this->belongsTo(RatePlan::class);
    }
}
