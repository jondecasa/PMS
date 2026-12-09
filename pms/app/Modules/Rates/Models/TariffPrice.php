<?php

namespace App\Modules\Rates\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Precio por noche de una tipología en una temporada, en la tarifa base o en la de un canal. */
class TariffPrice extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['price' => 'decimal:2', 'extra_adult' => 'decimal:2', 'extra_child' => 'decimal:2'];
}
