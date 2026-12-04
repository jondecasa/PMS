<?php

namespace App\Modules\Groups\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Grupo de reservas: varias habitaciones con un contacto que paga. Cada
 * habitación es una Reservation con group_id.
 *
 * @property string $code
 * @property string $name
 */
class ReservationGroup extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class, 'group_id');
    }

    /** Habitaciones vivas del grupo (sin las canceladas ni los no presentados). */
    public function activeReservations(): HasMany
    {
        return $this->reservations()->whereNotIn('status', [Reservation::CANCELLED, Reservation::NO_SHOW]);
    }
}
