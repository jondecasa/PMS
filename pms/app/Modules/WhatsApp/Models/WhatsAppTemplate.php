<?php

namespace App\Modules\WhatsApp\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Plantilla de Meta que se usa para un tipo de mensaje en un alojamiento.
 *
 * @property string $kind
 * @property bool $enabled
 * @property string $name
 * @property array<int, string> $params marcadores de {{1}}, {{2}}…
 */
class WhatsAppTemplate extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'whatsapp_templates';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['enabled' => 'boolean', 'params' => 'array'];
}
