<?php

namespace App\Modules\Mail\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Email recibido en el buzón del alojamiento.
 *
 * @property string $property_id
 * @property string $message_id
 * @property string $from_email
 * @property ?string $from_name
 * @property ?string $subject
 * @property ?string $body
 * @property ?string $reservation_id
 * @property ?string $customer_id
 */
class MailMessage extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['body' => TenantEncrypted::class, 'received_at' => 'datetime', 'read_at' => 'datetime'];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }
}
