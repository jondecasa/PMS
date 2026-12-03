<?php

namespace App\Modules\Payments\Models;

use App\Modules\Properties\Models\LegalEntity;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cuenta de cobro de una sociedad fiscal (property_id null) o propia de un
 * alojamiento (property_id): Stripe Connect (Standard) o el
 * TPV virtual Redsys de su banco. La clave de Redsys va cifrada con la
 * clave propia del cliente y nunca sale del servidor.
 *
 * @property string $provider
 * @property string $status
 */
class PaymentAccount extends Model
{
    use BelongsToTenant, HasUuids;

    public const PROVIDERS = ['stripe' => 'Stripe', 'redsys' => 'Redsys (TPV virtual de tu banco)'];

    protected $guarded = ['id', 'tenant_id'];
    protected $hidden = ['redsys_secret'];
    protected $casts = ['redsys_secret' => TenantEncrypted::class];

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Properties\Models\Property::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function summary(): string
    {
        return match ($this->provider) {
            'stripe' => 'Stripe · '.($this->stripe_account_id ?? 'sin conectar'),
            'redsys' => "Redsys · FUC {$this->redsys_merchant_code} · terminal {$this->redsys_terminal}".($this->environment === 'test' ? ' ('.__('pruebas').')' : ''),
            default => $this->provider,
        };
    }
}
