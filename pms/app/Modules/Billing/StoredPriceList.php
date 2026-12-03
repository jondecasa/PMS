<?php

namespace App\Modules\Billing;

use Illuminate\Database\Eloquent\Model;

/**
 * Tarifa guardada en el directorio (se gestiona en la sección Plataforma).
 * Para calcular precios se usa PriceList::version(), no este modelo.
 *
 * @property string $version
 * @property bool $is_current
 */
class StoredPriceList extends Model
{
    protected $connection = 'directory';
    protected $table = 'price_lists';
    protected $primaryKey = 'version';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = [
        'linear' => 'array',
        'tiers' => 'array',
        'base_fee' => 'decimal:2',
        'floor_per_unit' => 'decimal:2',
        'annual_discount' => 'decimal:4',
        'vat_rate' => 'decimal:2',
        'is_current' => 'boolean',
    ];

    /** Configuración con la forma de config/billing.php. */
    public function definition(): array
    {
        return array_filter([
            'name' => $this->name,
            'currency' => $this->currency,
            'base_fee' => (string) $this->base_fee,
            'floor_per_unit' => (string) $this->floor_per_unit,
            'linear' => $this->linear,
            'tiers' => $this->tiers,
            'annual_discount' => (string) $this->annual_discount,
            'vat_rate' => (string) $this->vat_rate,
        ], fn ($v) => $v !== null);
    }
}
