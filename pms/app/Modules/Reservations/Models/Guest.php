<?php

namespace App\Modules\Reservations\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Huésped registrado para el parte de viajeros (RD 933/2021).
 * Documento, soporte, fecha de nacimiento, domicilio y contacto, cifrados con
 * la clave del cliente.
 */
class Guest extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'is_holder' => 'boolean',
        'document_number' => TenantEncrypted::class,
        'birth_date' => TenantEncrypted::class,
        'document_support' => TenantEncrypted::class,
        'address' => TenantEncrypted::class,
        'phone' => TenantEncrypted::class,
        'email' => TenantEncrypted::class,
        'document_issued_at' => 'date:Y-m-d',
    ];

    protected $hidden = ['document_number', 'birth_date', 'document_support', 'address', 'phone', 'email'];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }
}
