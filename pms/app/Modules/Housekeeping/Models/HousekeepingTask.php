<?php

namespace App\Modules\Housekeeping\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Una tarea del parte de gobernanta hecha en una unidad un día (quién y cuándo). */
class HousekeepingTask extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    /** Tareas del parte, en el orden de las columnas. */
    public const TASKS = [
        'towels' => 'Toallas',
        'sheets' => 'Sábanas',
        'extra' => 'Limpieza extra',
        'amenities' => 'Set de baño',
        'faucets' => 'Grifos',
        'windows' => 'Cristales',
    ];

    protected $guarded = ['id', 'tenant_id'];
    // «date» se guarda como texto AAAA-MM-DD (día local del alojamiento) para poder compararlo tal cual.
    protected $casts = ['created_at' => 'datetime'];
}
