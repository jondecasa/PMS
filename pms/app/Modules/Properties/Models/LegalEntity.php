<?php

namespace App\Modules\Properties\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sociedad fiscal (NIF) de un cliente. Cada una tiene sus series de facturas
 * y su sistema fiscal: Verifactu (territorio común) o TicketBAI (Araba,
 * Bizkaia o Gipuzkoa). Un hotel y unos apartamentos del mismo dueño pueden
 * ser sociedades distintas.
 */
class LegalEntity extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    /** El certificado y las contraseñas nunca salen hacia el navegador. */
    protected $hidden = ['tbai_certificate', 'tbai_certificate_password', 'ses_ws_password'];

    protected $casts = [
        'tbai_certificate' => TenantEncrypted::class,
        'tbai_certificate_password' => TenantEncrypted::class,
        'tbai_certificate_info' => 'array',
        'ses_ws_password' => TenantEncrypted::class,
    ];

    public function usesTicketBai(): bool
    {
        return $this->tax_system === 'ticketbai';
    }

    public function properties(): HasMany
    {
        return $this->hasMany(Property::class);
    }
}
