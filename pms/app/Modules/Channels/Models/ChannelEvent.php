<?php

namespace App\Modules\Channels\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Registro de actividad con Channex: reservas que entran, envíos de
 * disponibilidad y precios, y errores (p. ej. una reserva sin unidad libre).
 *
 * @property string $direction
 * @property string $kind
 * @property string $status
 * @property string $message
 */
class ChannelEvent extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['payload' => 'array', 'attempts' => 'integer'];
}
