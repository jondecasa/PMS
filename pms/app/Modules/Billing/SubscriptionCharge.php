<?php

namespace App\Modules\Billing;

use Illuminate\Database\Eloquent\Model;

/** Cobro mensual de la suscripción de un cliente (en el directorio). */
class SubscriptionCharge extends Model
{
    protected $connection = 'directory';
    protected $guarded = [];
    protected $casts = ['lines' => 'array', 'net' => 'decimal:2', 'vat' => 'decimal:2', 'total' => 'decimal:2', 'paid_at' => 'datetime', 'attempts' => 'integer'];

    public const STATUS = [
        'pending' => 'Pendiente',
        'open' => 'Emitida, pendiente de cobro',
        'paid' => 'Pagada',
        'failed' => 'Cobro fallido',
        'void' => 'Anulada',
    ];
}
