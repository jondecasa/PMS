<?php

namespace App\Modules\Channels\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Canal de venta (OTA) conectado en un alojamiento.
 *
 * @property string $property_id
 * @property string $code
 * @property ?string $channex_channel_id
 * @property ?string $external_id
 * @property ?string $title
 * @property bool $active
 */
class SalesChannel extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['active' => 'boolean', 'connected_at' => 'datetime'];
}
