<?php

namespace App\Modules\Cash\Models;

use App\Models\User;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Payment;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Turno de caja de un usuario en un alojamiento: se abre con un fondo y se
 * cierra contando el efectivo. Lo cerrado ya no cambia.
 *
 * @property string $opening_float
 * @property \Illuminate\Support\Carbon $opened_at
 * @property \Illuminate\Support\Carbon|null $closed_at
 */
class CashShift extends Model
{
    use BelongsToTenant, HasUuids;

    /** Billetes y monedas del euro para el recuento. */
    public const DENOMINATIONS = ['500', '200', '100', '50', '20', '10', '5', '2', '1', '0.50', '0.20', '0.10', '0.05', '0.02', '0.01'];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'opened_at' => 'datetime', 'closed_at' => 'datetime',
        'opening_float' => 'decimal:2', 'expected_cash' => 'decimal:2', 'counted_cash' => 'decimal:2', 'difference' => 'decimal:2', 'counted_card' => 'decimal:2',
        'totals' => 'array', 'count_detail' => 'array',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }
}
