<?php

namespace App\Modules\Billing;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;

/**
 * Mide las unidades facturables de los clientes de ESTA celda y guarda la
 * foto del mes en el directorio. Cada celda mide a sus clientes; el
 * directorio reúne el uso de todas para cobrar.
 *
 * Unidad facturable = unidad alquilable dada de alta (habitación,
 * apartamento, cama o parcela), en todos los alojamientos del cliente.
 */
class UsageMeter
{
    public function __construct(private TenantContext $context) {}

    /** @return array{units: int, properties: int} */
    public function measure(Tenant $tenant): array
    {
        return $this->context->run($tenant, fn () => [
            'units' => Unit::count(),
            'properties' => Property::count(),
        ]);
    }

    /** Presupuesto actual del cliente con SU tarifa (la que contrató). */
    public function quoteFor(Tenant $tenant): Quote
    {
        $entry = DirectoryTenant::find($tenant->id);

        return PriceList::version($entry?->price_list)->quote($this->measure($tenant)['units'], $entry?->billing_cycle ?? 'monthly');
    }

    /** Guarda (o actualiza) la foto del periodo. Idempotente: repetirla el mismo mes la sobrescribe. */
    public function snapshot(Tenant $tenant, string $period): UsageSnapshot
    {
        $entry = DirectoryTenant::findOrFail($tenant->id);
        $usage = $this->measure($tenant);
        $quote = PriceList::version($entry->price_list)->quote($usage['units'], $entry->billing_cycle ?? 'monthly');

        return UsageSnapshot::updateOrCreate(
            ['tenant_id' => $tenant->id, 'period' => $period],
            [
                'billable_units' => $usage['units'],
                'properties' => $usage['properties'],
                'price_list' => $quote->priceList,
                'billing_cycle' => $quote->cycle,
                'monthly_amount' => $quote->monthly,
                'quote' => $quote->toArray(),
                'cell_id' => config('cells.id'),
            ],
        );
    }
}
