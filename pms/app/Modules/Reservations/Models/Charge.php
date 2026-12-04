<?php

namespace App\Modules\Reservations\Models;

use App\Models\User;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Línea extra de la ficha de una reserva. Se anula, nunca se borra.
 *
 * @property string $amount
 * @property \Illuminate\Support\Carbon|null $voided_at
 */
class Charge extends Model
{
    use BelongsToTenant, HasUuids;

    /** Categorías y su IVA por defecto en España (importes con IVA incluido). */
    public const CATEGORIES = [
        'restauracion' => ['label' => 'Restauración', 'vat' => 10],
        'minibar' => ['label' => 'Minibar', 'vat' => 10],
        'parking' => ['label' => 'Parking', 'vat' => 21],
        'lavanderia' => ['label' => 'Lavandería', 'vat' => 21],
        'actividad' => ['label' => 'Actividad', 'vat' => 21],
        'otros' => ['label' => 'Otros', 'vat' => 21],
    ];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'service_date' => 'date:Y-m-d',
        'voided_at' => 'datetime',
        'tax_detail' => 'array',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('voided_at');
    }
}
