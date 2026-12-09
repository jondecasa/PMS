<?php

namespace App\Modules\Surveys\Models;

use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Encuesta de una reserva: el enlace enviado y, si contestó, su respuesta.
 *
 * @property string $property_id
 * @property string $reservation_id
 * @property ?string $token_hash
 * @property ?\Illuminate\Support\Carbon $sent_at
 * @property ?\Illuminate\Support\Carbon $answered_at
 * @property ?string $score
 * @property ?string $comment
 */
class Survey extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['sent_at' => 'datetime', 'answered_at' => 'datetime', 'score' => 'decimal:2'];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class);
    }
}
