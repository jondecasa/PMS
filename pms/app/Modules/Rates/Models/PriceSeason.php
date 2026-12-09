<?php

namespace App\Modules\Rates\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Temporada de un alojamiento (Baja, Media, Alta…), con su color para pintarla en el calendario. */
class PriceSeason extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['sort' => 'integer'];

    public function days(): HasMany
    {
        return $this->hasMany(PriceSeasonDay::class);
    }
}
