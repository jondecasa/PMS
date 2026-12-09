<?php

namespace App\Modules\Customers\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cliente: quien reserva, con su historial en todos los alojamientos de la
 * cuenta. Las notas y la lista negra son internas: nunca llegan al huésped.
 *
 * @property string $name
 * @property ?string $email
 * @property bool $blocked
 * @property ?string $document_type
 * @property ?string $document_number
 */
class Customer extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['loyalty_locked' => 'boolean', 'loyalty_since' => 'date', 'vip' => 'boolean', 'blocked' => 'boolean', 'blocked_at' => 'datetime', 'document_number' => TenantEncrypted::class];

    protected $hidden = ['document_number'];

    /** Nivel del club de fidelización. */
    public function loyaltyLevel(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Modules\Loyalty\Models\LoyaltyLevel::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /** Clave del teléfono para reconocerlo: los últimos 9 dígitos (sin prefijo de país). */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) >= 6 ? substr($digits, -9) : null;
    }

    public static function normalizeEmail(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** Lo que se ve de un cliente en listas, buscador y ficha de reserva. */
    public function toSummary(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'email' => $this->email, 'phone' => $this->phone, 'locale' => $this->locale,
            'country' => $this->country, 'vip' => $this->vip, 'loyalty' => $this->loyalty_level_id ? $this->loyaltyLevel?->toTag() : null, 'blocked' => $this->blocked, 'blocked_reason' => $this->blocked_reason,
            // Documento del titular la última vez que se registraron sus huéspedes.
            'document_type' => $this->document_type, 'document_number' => $this->document_number,
        ];
    }
}
