<?php

namespace App\Modules\Properties\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tipología de unidad (doble, suite, apartamento 4 pax...). Catálogo común a
 * toda la cuenta: la misma tipología sirve para varios alojamientos.
 *
 * @property int $capacity
 * @property string $base_rate  precio por noche por defecto de sus unidades
 */
class UnitType extends Model
{
    use BelongsToTenant, HasUuids;

    /** Servicios que se pueden marcar en una tipología (se ven en el motor de reservas). */
    public const AMENITIES = [
        'wifi' => 'Wifi',
        'ac' => 'Aire acondicionado',
        'heating' => 'Calefacción',
        'tv' => 'Televisión',
        'bathtub' => 'Bañera',
        'jacuzzi' => 'Bañera de hidromasaje',
        'shower' => 'Ducha',
        'balcony' => 'Balcón',
        'terrace' => 'Terraza',
        'views' => 'Vistas',
        'kitchen' => 'Cocina',
        'minibar' => 'Minibar',
        'coffee' => 'Cafetera',
        'safe' => 'Caja fuerte',
        'desk' => 'Escritorio',
        'accessible' => 'Adaptada',
        'pets' => 'Admite mascotas',
        'non_smoking' => 'No se permite fumar',
    ];

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['capacity' => 'integer', 'base_rate' => 'decimal:2', 'included_guests' => 'integer', 'extra_adult' => 'decimal:2', 'extra_child' => 'decimal:2', 'size_m2' => 'integer', 'amenities' => 'array'];

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }
}
