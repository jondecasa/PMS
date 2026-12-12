<?php

namespace App\Modules\Payments\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tarjeta que el huésped dejó guardada al pagar, para cargos posteriores de
 * su estancia. La guarda la pasarela; aquí solo su referencia (cifrada).
 *
 * @property string $provider
 * @property ?string $brand
 * @property ?string $last4
 */
class SavedCard extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $hidden = ['secret'];
    protected $casts = [
        'secret' => TenantEncrypted::class,
        'revoked_at' => 'datetime',
        'exp_month' => 'integer',
        'exp_year' => 'integer',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }

    /** Referencia en la pasarela: Stripe {customer, payment_method}; Redsys {identifier, cof_txnid}. */
    public function reference(): array
    {
        return $this->secret ? (json_decode($this->secret, true) ?: []) : [];
    }

    public function expired(): bool
    {
        if (! $this->exp_year || ! $this->exp_month) {
            return false;
        }

        return now()->startOfMonth()->gt(now()->setDate($this->exp_year, $this->exp_month, 1)->startOfMonth());
    }

    public function label(): string
    {
        return trim(($this->brand ? ucfirst($this->brand) : __('Tarjeta')).' ···· '.($this->last4 ?? '····'));
    }
}
