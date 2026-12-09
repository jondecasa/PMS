<?php

namespace App\Modules\Loyalty\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * El club de fidelización de la cuenta (uno por empresa, para todos sus
 * alojamientos): nombre, periodo que cuenta para los niveles y si se anuncia
 * en el motor de reservas.
 *
 * @property bool $enabled
 * @property string $name
 * @property int|null $period_months
 * @property bool $show_in_booking
 */
class LoyaltyClub extends Model
{
    use BelongsToTenant, HasUuids;

    /** Periodos que se pueden elegir (meses; null = desde siempre). */
    public const PERIODS = [12, 24, 36];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['enabled' => 'boolean', 'show_in_booking' => 'boolean', 'period_months' => 'integer'];
}
