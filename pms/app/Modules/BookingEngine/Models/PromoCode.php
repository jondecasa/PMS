<?php

namespace App\Modules\BookingEngine\Models;

use App\Modules\Properties\Models\Property;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Código promocional del motor de reservas: un % de descuento sobre la
 * estancia (no sobre los extras), opcionalmente solo para estancias entre dos
 * fechas y con un mínimo de noches.
 *
 * @property string $code
 * @property string $percent
 */
class PromoCode extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['percent' => 'decimal:2', 'stay_from' => 'date', 'stay_to' => 'date', 'min_nights' => 'integer', 'active' => 'boolean', 'uses' => 'integer'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public static function normalize(?string $code): string
    {
        return mb_strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $code));
    }

    /** Motivo por el que no vale para esta estancia, o null si vale. */
    public function rejects(string $arrival, string $departure, int $nights): ?string
    {
        return match (true) {
            ! $this->active => __('Ese código promocional ya no está activo.'),
            $this->stay_from && $arrival < $this->stay_from->toDateString() => __('El código :code es para estancias del :from al :to.', ['code' => $this->code, 'from' => $this->stay_from->format('d/m/Y'), 'to' => $this->stay_to?->format('d/m/Y') ?? '…']),
            $this->stay_to && $departure > $this->stay_to->toDateString() => __('El código :code es para estancias del :from al :to.', ['code' => $this->code, 'from' => $this->stay_from?->format('d/m/Y') ?? '…', 'to' => $this->stay_to->format('d/m/Y')]),
            $this->min_nights && $nights < $this->min_nights => __('El código :code es para estancias de :n noches o más.', ['code' => $this->code, 'n' => $this->min_nights]),
            default => null,
        };
    }

    /** Precio con el descuento aplicado. */
    public function apply(string|float $amount): string
    {
        return number_format(round((float) $amount * (1 - (float) $this->percent / 100), 2), 2, '.', '');
    }

    public function toSettings(): array
    {
        return [
            ...$this->only('id', 'code', 'percent', 'min_nights', 'active', 'uses'),
            'stay_from' => $this->stay_from?->toDateString(),
            'stay_to' => $this->stay_to?->toDateString(),
        ];
    }
}
