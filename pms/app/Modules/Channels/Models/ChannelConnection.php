<?php

namespace App\Modules\Channels\Models;

use App\Modules\Properties\Models\Property;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Alojamiento conectado a Channex.
 *
 * @property string $property_id
 * @property string $channex_property_id
 * @property bool $active
 */
class ChannelConnection extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = [
        'active' => 'boolean',
        'closed_for_billing' => 'boolean',
        'last_push_at' => 'datetime',
        'last_pull_at' => 'datetime',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ChannelMapping::class, 'property_id', 'property_id');
    }
}
