<?php

namespace App\Modules\Invoicing\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de facturación Verifactu (alta o anulación), encadenado por
 * huella con el anterior de la misma sociedad. Solo cambia su estado de envío.
 *
 * @property string $hash
 * @property string $status
 */
class VerifactuRecord extends Model
{
    use BelongsToTenant, HasUuids, Immutable;

    protected array $mutable = ['status', 'aeat_csv', 'aeat_response', 'attempts', 'sent_at'];
    protected $guarded = ['id', 'tenant_id'];
    protected $casts = ['sent_at' => 'datetime', 'sequence' => 'integer'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
