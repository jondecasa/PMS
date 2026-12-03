<?php

namespace App\Modules\Properties\Models;

use App\Models\User;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un alojamiento (establecimiento): su código de SES.Hospedajes, tasa
 * turística, unidades y planning. Pertenece a una sociedad fiscal.
 */
class Property extends Model
{
    use BelongsToTenant, HasUuids;

    public const TYPES = [
        'hotel' => 'Hotel',
        'apartamentos' => 'Apartamentos',
        'rural' => 'Casa rural',
        'hostal' => 'Hostal',
        'albergue' => 'Albergue',
        'camping' => 'Camping',
    ];

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['auto_inspect_stayovers' => 'boolean', 'auto_inspect_last_run' => 'date', 'weekend_percent' => 'decimal:2'];

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class)->orderBy('sort');
    }

    /** Usuarios con acceso explícito (además de los que ven todos los alojamientos). */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('tenant_id');
    }
}
