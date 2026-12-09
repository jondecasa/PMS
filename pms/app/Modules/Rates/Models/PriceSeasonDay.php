<?php

namespace App\Modules\Rates\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** La temporada de un día en un alojamiento («date» se guarda como AAAA-MM-DD). */
class PriceSeasonDay extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $guarded = ['id', 'tenant_id'];
}
