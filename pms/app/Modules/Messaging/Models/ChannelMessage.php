<?php

namespace App\Modules\Messaging\Models;

use App\Models\User;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensaje con el huésped de una OTA (Airbnb, Booking.com…), a través de Channex.
 *
 * @property string $direction out | in
 * @property string $status sent | failed | received
 */
class ChannelMessage extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['body' => TenantEncrypted::class, 'sent_at' => 'datetime', 'read_at' => 'datetime'];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
