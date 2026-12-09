<?php

namespace App\Modules\Mail\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\Encryption\TenantEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Cuenta de correo de un alojamiento: los emails al huésped salen desde ella
 * (SMTP) y las respuestas se leen de su buzón (IMAP). Contraseñas cifradas con
 * la clave del cliente y nunca enviadas al navegador.
 *
 * @property string $property_id
 * @property string $email
 * @property ?string $from_name
 * @property string $smtp_host
 * @property int $smtp_port
 * @property string $smtp_encryption
 * @property ?string $smtp_username
 * @property ?string $smtp_password
 * @property bool $imap_enabled
 * @property ?string $imap_host
 * @property int $imap_port
 * @property string $imap_encryption
 * @property ?string $imap_username
 * @property ?string $imap_password
 * @property string $imap_folder
 * @property ?int $imap_last_uid
 * @property ?string $smtp_error
 * @property ?string $imap_error
 */
class MailAccount extends Model
{
    use BelongsToTenant, HasUuids;

    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    protected $guarded = ['id', 'tenant_id'];
    protected $hidden = ['smtp_password', 'imap_password'];
    protected $casts = [
        'smtp_password' => TenantEncrypted::class,
        'imap_password' => TenantEncrypted::class,
        'imap_enabled' => 'boolean',
        'smtp_port' => 'integer',
        'imap_port' => 'integer',
        'imap_last_uid' => 'integer',
        'smtp_checked_at' => 'datetime',
        'imap_checked_at' => 'datetime',
    ];
}
