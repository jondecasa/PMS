<?php

namespace App\Modules\Invoicing\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Serie de facturación de una sociedad para un año. Numeración correlativa sin
 * huecos. Con prefijo, es la serie propia de un alojamiento (PAJ-S2026-000001);
 * la cadena Verifactu sigue siendo una por sociedad.
 */
class InvoiceSeries extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'invoice_series';
    protected $guarded = ['id', 'tenant_id'];

    /** Código de serie por tipo de factura. */
    public const CODES = ['F1' => 'F', 'F2' => 'S', 'R4' => 'R', 'R5' => 'R'];

    public function format(int $number): string
    {
        return ($this->prefix ? "{$this->prefix}-" : '').sprintf('%s%d-%06d', $this->code, $this->year, $number);
    }
}
