<?php

namespace App\Modules\Reservations\Models;

use App\Models\User;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un cobro (o devolución, en negativo) de una reserva o de una venta del TPV
 * (factura sin reserva: invoice_id).
 *
 * @property string $amount
 * @property string $method
 * @property \Illuminate\Support\Carbon $paid_at
 */
class Payment extends Model
{
    use BelongsToTenant, HasUuids;

    public const METHODS = [
        'cash' => 'Efectivo',
        'card' => 'Tarjeta (datáfono)',
        'transfer' => 'Transferencia',
        'online' => 'Tarjeta online',
        'channel' => 'Cobrado por el canal',
        'other' => 'Otro',
    ];

    /** Los que se pueden elegir al cobrar en recepción. */
    public const MANUAL = ['cash', 'card', 'transfer', 'other'];

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['amount' => 'decimal:2', 'paid_at' => 'datetime'];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Invoicing\Models\Invoice::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Properties\Models\Property::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
