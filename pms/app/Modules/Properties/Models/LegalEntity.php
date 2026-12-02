<?php

namespace App\Modules\Properties\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sociedad fiscal (NIF) de un cliente. Cada una tendrá sus series de
 * facturas y su registro en Verifactu. Un hotel y unos apartamentos del
 * mismo dueño pueden ser sociedades distintas.
 */
class LegalEntity extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }
}
