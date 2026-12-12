<?php

namespace App\Modules\Invoicing\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fichero TicketBAI de una factura: alta o anulación (firmados) o subsanación
 * de un alta rechazada (Zuzendu, sin firma, apunta al alta en
 * corrects_record_id). Las altas se encadenan con la firma de la anterior de
 * la misma sociedad. Inmutable salvo su estado de envío a la hacienda foral.
 *
 * @property string $kind
 * @property string $status
 * @property string $signature_value
 */
class TicketBaiRecord extends Model
{
    use BelongsToTenant, HasUuids, Immutable;

    protected $table = 'ticketbai_records';

    protected array $mutable = ['status', 'response_code', 'response', 'attempts', 'sent_at'];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['sent_at' => 'datetime', 'sequence' => 'integer'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
