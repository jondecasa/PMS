<?php

namespace App\Modules\GuestEmails\Models;

use App\Models\User;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un email enviado (o que no se pudo enviar) a un huésped.
 *
 * @property string $kind
 * @property bool $manual
 * @property string $status sent | failed | skipped
 */
class GuestEmailLog extends Model
{
    use BelongsToTenant, HasUuids;

    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['manual' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
