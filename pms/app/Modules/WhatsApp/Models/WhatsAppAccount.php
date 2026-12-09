<?php

namespace App\Modules\WhatsApp\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Número de WhatsApp Business de un alojamiento (WhatsApp Cloud API).
 *
 * @property string $phone_number_id
 * @property string|null $display_phone
 * @property string $access_token
 * @property bool $active
 */
class WhatsAppAccount extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'whatsapp_accounts';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['access_token'];

    protected $casts = ['access_token' => TenantEncrypted::class, 'active' => 'boolean'];
}
