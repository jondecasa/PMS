<?php

namespace App\Modules\Properties\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Unidad alquilable: habitación, apartamento, cama o parcela.
 *
 * En mantenimiento no admite reservas nuevas (ni que se muevan a ella); las
 * que ya tenía siguen en pie para que recepción decida qué hacer con ellas.
 *
 * @property string $property_id
 * @property string $unit_type_id
 * @property ?string $base_rate  precio propio; null = el de la tipología
 * @property bool $maintenance
 */
class Unit extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['base_rate' => 'decimal:2', 'maintenance' => 'boolean', 'maintenance_since' => 'datetime'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unitType(): BelongsTo
    {
        return $this->belongsTo(UnitType::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /** Precio base por noche: el propio o, si no tiene, el de su tipología. */
    public function rate(): string
    {
        return (string) ($this->base_rate ?? $this->unitType->base_rate);
    }

    /** Fotos en orden: la primera es la portada. */
    public function photos(): HasMany
    {
        return $this->hasMany(UnitPhoto::class)->orderBy('sort')->orderBy('created_at');
    }

    public function scopeBookable(Builder $q): Builder
    {
        return $q->where('maintenance', false);
    }
}
