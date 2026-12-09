<?php

namespace App\Modules\Rates\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Tarifa de un canal en un alojamiento: la base más un %, o precios propios; y su comisión. */
class ChannelTariff extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['percent' => 'decimal:2', 'own_prices' => 'boolean', 'commission_percent' => 'decimal:2'];
}
