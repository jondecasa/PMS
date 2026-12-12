<?php

namespace App\Modules\Invoicing\Models;

use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Factura emitida. Inmutable salvo su estado (rectificada / anulada).
 *
 * @property string $type
 * @property string $number
 * @property \Illuminate\Support\Carbon $issue_date
 */
class Invoice extends Model
{
    use BelongsToTenant, HasUuids, Immutable;

    public const TYPES = [
        'F1' => 'Factura completa',
        'F2' => 'Factura simplificada',
        'R4' => 'Rectificativa',
        'R5' => 'Rectificativa de simplificada',
    ];

    /** Límite de la factura simplificada en hostelería (RD 1619/2012, art. 4.2). */
    public const SIMPLIFIED_LIMIT = 3000;

    protected array $mutable = ['status', 'voided_at', 'void_reason'];

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'issue_date' => 'date:Y-m-d',
        'base_total' => 'decimal:2',
        'vat_total' => 'decimal:2',
        'total' => 'decimal:2',
        'voided_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position');
    }

    public function records(): HasMany
    {
        return $this->hasMany(VerifactuRecord::class)->orderBy('sequence');
    }

    /** Registro de alta (el que va en el QR). */
    public function altaRecord(): HasOne
    {
        // El último alta: si el primero se rechazó, el que lo corrige.
        return $this->hasOne(VerifactuRecord::class)->where('kind', 'alta')->orderByDesc('sequence');
    }

    /** Ficheros TicketBAI (sociedades del País Vasco). */
    public function tbaiRecords(): HasMany
    {
        return $this->hasMany(TicketBaiRecord::class)->orderBy('sequence');
    }

    public function tbaiAlta(): HasOne
    {
        return $this->hasOne(TicketBaiRecord::class)->where('kind', 'alta');
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function rectified(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rectified_invoice_id');
    }

    public function isRectification(): bool
    {
        return in_array($this->type, ['R4', 'R5'], true);
    }

    /** Desglose de IVA por tipo: [rate => [base, vat]]. */
    public function vatBreakdown(): array
    {
        $out = [];
        foreach ($this->lines as $l) {
            if ($l->not_subject) {
                continue; // fuera del IVA (tasa turística): va en notSubjectTotal()
            }
            $k = (string) $l->vat_rate;
            $out[$k] ??= ['rate' => $l->vat_rate, 'base' => '0.00', 'vat' => '0.00'];
            $out[$k]['base'] = bcadd($out[$k]['base'], (string) $l->base, 2);
            $out[$k]['vat'] = bcadd($out[$k]['vat'], (string) $l->vat, 2);
        }
        ksort($out, SORT_NUMERIC);

        return array_values($out);
    }

    /** Importe no sujeto a IVA (la tasa turística), o '0.00'. */
    public function notSubjectTotal(): string
    {
        return $this->lines->where('not_subject', true)->reduce(fn ($s, $l) => bcadd($s, (string) $l->amount, 2), '0.00');
    }
}
