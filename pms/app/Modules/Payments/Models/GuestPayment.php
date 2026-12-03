<?php

namespace App\Modules\Payments\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cobro con tarjeta a un huésped (cobro directo o preautorización/fianza).
 *
 * @property string $kind
 * @property string $status
 * @property string $amount
 */
class GuestPayment extends Model
{
    use BelongsToTenant, HasUuids;

    public const STATUS = [
        'pending' => 'Enlace enviado, pendiente de pago',
        'paid' => 'Pagado',
        'authorized' => 'Fianza retenida',
        'released' => 'Fianza liberada',
        'failed' => 'Pago rechazado',
        'expired' => 'Enlace caducado',
    ];

    protected $guarded = ['id', 'tenant_id'];
    protected $hidden = ['token_hash'];
    protected $casts = [
        'amount' => 'decimal:2',
        'captured_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }

    /** Importe cobrado de verdad (pagado o capturado), menos devoluciones. */
    public function netCollected(): string
    {
        $base = $this->kind === 'preauth' ? (string) $this->captured_amount : ($this->status === 'paid' ? (string) $this->amount : '0');

        return bcsub($base, (string) $this->refunded_amount, 2);
    }
}
