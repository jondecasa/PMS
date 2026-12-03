<?php

namespace App\Modules\Channels\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Fechas con cambios de disponibilidad o precios pendientes de enviar a Channex. */
class ChannelPending extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'channel_pending';
    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['date_from' => 'immutable_date', 'date_to' => 'immutable_date'];
}
