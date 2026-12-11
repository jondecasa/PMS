<?php

namespace App\Modules\Ses\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una comunicación de reserva a SES.Hospedajes: alta (A) o anulación (B).
 *
 * @property string $reservation_id
 * @property string $type
 * @property string $operation
 * @property ?string $cancels_id
 * @property string $status
 * @property ?string $fingerprint
 * @property ?string $lot
 * @property ?string $reference
 * @property ?string $error
 * @property ?\Illuminate\Support\Carbon $voided_at
 * @property ?\Illuminate\Support\Carbon $submitted_at
 * @property ?\Illuminate\Support\Carbon $sent_at
 */
class SesCommunication extends Model
{
    use BelongsToTenant, HasUuids;

    public const ALTA = 'A';

    public const ANULACION = 'B';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'voided_at' => 'datetime',
        'submitted_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function cancels(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cancels_id');
    }
}
