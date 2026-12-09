<?php

namespace App\Modules\Rates\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Coste de una estancia para el alojamiento (limpieza, lavandería…), sin IVA y con su % de IVA. */
class UnitCost extends Model
{
    use BelongsToTenant, HasUuids;

    public const PER = ['stay' => 'Por estancia', 'night' => 'Por noche', 'guest_night' => 'Por persona y noche'];

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['amount' => 'decimal:2', 'vat_percent' => 'decimal:2', 'sort' => 'integer'];

    /** Importe con IVA. */
    public function gross(): float
    {
        return round((float) $this->amount * (1 + (float) $this->vat_percent / 100), 2);
    }

    /** Coste con IVA de una estancia. */
    public function forStay(int $nights, int $guests): float
    {
        return $this->gross() * match ($this->per) {
            'night' => $nights,
            'guest_night' => $nights * $guests,
            default => 1,
        };
    }
}
