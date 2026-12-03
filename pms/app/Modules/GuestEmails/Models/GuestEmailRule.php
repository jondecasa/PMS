<?php

namespace App\Modules\GuestEmails\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuándo se envía un tipo de email en un alojamiento.
 *
 * @property string $kind
 * @property bool $enabled
 * @property int $offset_days
 * @property int $send_hour
 * @property bool $include_channels
 */
class GuestEmailRule extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['enabled' => 'boolean', 'offset_days' => 'integer', 'send_hour' => 'integer', 'include_channels' => 'boolean'];
}
