<?php

namespace App\Modules\Invoicing\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Línea de factura (importes con IVA incluido; base y cuota calculadas al emitir). */
class InvoiceLine extends Model
{
    use BelongsToTenant, HasUuids, Immutable;

    public $timestamps = false;
    protected array $mutable = [];
    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'base' => 'decimal:2',
        'vat' => 'decimal:2',
        'not_subject' => 'boolean',
    ];
}
