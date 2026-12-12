<?php

namespace App\Modules\Reservations\Models;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $unit_id
 * @property string $property_id
 * @property Carbon $arrival
 * @property Carbon $departure
 * @property string $status
 */
class Reservation extends Model
{
    use BelongsToTenant, HasUuids;

    /** Reserva web a la espera del pago: ocupa la unidad hasta hold_expires_at. */
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const CHECKED_IN = 'checked_in';
    public const CHECKED_OUT = 'checked_out';
    public const CANCELLED = 'cancelled';
    public const NO_SHOW = 'no_show';

    /** Estados que ocupan la unidad (para el día a día: llegadas, planning, avisos). */
    public const BLOCKING = [self::CONFIRMED, self::CHECKED_IN];

    /** Estados que impiden otra reserva en la misma unidad y fechas. */
    public const OCCUPYING = [self::PENDING, self::CONFIRMED, self::CHECKED_IN];

    /** Canales de venta propia (sin OTA): precio del PMS y emails del alojamiento. */
    public const OWN_CHANNELS = ['direct', 'web'];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'arrival' => 'date:Y-m-d',
        'nightly' => 'array',
        'departure' => 'date:Y-m-d',
        'adults' => 'integer',
        'children' => 'integer',
        'total' => 'decimal:2',
        'paid' => 'decimal:2',
        'extras' => 'decimal:2',
        'checked_in_at' => 'datetime',
        'checked_out_at' => 'datetime',
        'signed_at' => 'datetime',
        'ses_sent_at' => 'datetime',
        'checkin_link_sent_at' => 'datetime',
        'online_checkin_at' => 'datetime',
        'hold_expires_at' => 'datetime',
        'ota_collects' => 'boolean',
        'channel_notice' => 'array',
        'card_invalid_at' => 'datetime',
    ];

    /** El hash del enlace de check-in nunca sale del servidor. */
    protected $hidden = ['checkin_token_hash'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** Factura vigente de la reserva (null si no hay o se rectificó/anuló). */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Invoicing\Models\Invoice::class);
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class)->orderBy('service_date')->orderBy('created_at');
    }

    public function guests(): HasMany
    {
        return $this->hasMany(Guest::class);
    }

    public function nights(): int
    {
        return (int) $this->arrival->diffInDays($this->departure);
    }

    /** Reservas activas que se solapan con [arrival, departure) en una unidad. */
    public function scopeOverlapping(Builder $q, string $unitId, string $arrival, string $departure): Builder
    {
        return $q->where('unit_id', $unitId)
            ->whereIn('status', self::OCCUPYING)
            ->where('arrival', '<', $departure)
            ->where('departure', '>', $arrival);
    }

    /** Reservas activas que aún no han terminado (en casa o por llegar). */
    public function scopeUpcoming(Builder $q): Builder
    {
        return $q->whereIn('status', self::BLOCKING)->where('departure', '>', now()->toDateString());
    }

    /** Reservas que tocan el rango visible del planning. */
    public function scopeBetween(Builder $q, string $from, string $to): Builder
    {
        return $q->where('arrival', '<', $to)->where('departure', '>', $from);
    }

    /** Ficha de cliente de quien reserva. */
    public function customer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Modules\Customers\Models\Customer::class);
    }

    /** Plan de tarifa con el que se calculó el precio (null = sin plan). */
    public function ratePlan(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Modules\Rates\Models\RatePlan::class);
    }
}
