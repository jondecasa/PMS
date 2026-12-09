<?php

namespace App\Modules\Mail\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Aviso por email al equipo de un alojamiento.
 *
 * @property string $property_id
 * @property string $kind
 * @property bool $enabled
 * @property string $recipients
 */
class MailAlert extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['enabled' => 'boolean'];

    /** @return array<int, string> */
    public function addresses(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->recipients)), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }
}
