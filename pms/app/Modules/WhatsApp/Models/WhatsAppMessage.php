<?php

namespace App\Modules\WhatsApp\Models;

use App\Models\User;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un mensaje de WhatsApp enviado al huésped o recibido de él.
 *
 * @property string $direction out | in
 * @property string|null $kind
 * @property string $status sent | delivered | read | failed | skipped | received
 */
class WhatsAppMessage extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'whatsapp_messages';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['manual' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
