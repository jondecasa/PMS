<?php

namespace App\Modules\Billing;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/**
 * Mide las unidades facturables de los clientes de ESTA celda y guarda la
 * foto del mes en el directorio. Cada celda mide a sus clientes; el
 * directorio reúne el uso de todas para cobrar.
 *
 * Se factura POR ALOJAMIENTO: cada uno con su tarifa (la que le asigna la
 * plataforma o, si no tiene, la por defecto del cliente), su foto y su
 * factura. Unidad facturable = unidad alquilable dada de alta (habitación,
 * apartamento, cama o parcela) del alojamiento.
 */
class UsageMeter
{
    public function __construct(private TenantContext $context) {}

    /** @return array{units: int, properties: int} totales del cliente */
    public function measure(Tenant $tenant): array
    {
        return $this->context->run($tenant, fn () => [
            'units' => Unit::count(),
            'properties' => Property::count(),
        ]);
    }

    /**
     * Cada alojamiento con sus unidades, su tarifa efectiva y su presupuesto.
     *
     * @return Collection<int, array{id: string, name: string, type: string, city: ?string, units: int, own_price_list: ?string, own_billing_cycle: ?string, price_list: string, billing_cycle: string, quote: Quote}>
     */
    public function properties(Tenant $tenant): Collection
    {
        $entry = DirectoryTenant::find($tenant->id);

        return $this->context->run($tenant, fn () => Property::withCount('units')->orderBy('created_at')->orderBy('name')->get()
            ->map(function (Property $p) use ($entry) {
                $version = $p->price_list ?: $entry?->price_list;
                $cycle = $p->billing_cycle ?: ($entry?->billing_cycle ?? 'monthly');
                $quote = PriceList::version($version)->quote($p->units_count, $cycle);

                return [
                    'id' => $p->id, 'name' => $p->name, 'type' => $p->type, 'city' => $p->city,
                    'units' => $p->units_count,
                    'own_price_list' => $p->price_list,
                    'own_billing_cycle' => $p->billing_cycle,
                    'price_list' => $quote->priceList,
                    'billing_cycle' => $cycle,
                    'quote' => $quote,
                ];
            }));
    }

    /**
     * Guarda (o actualiza) la foto del periodo de cada alojamiento. Idempotente:
     * repetirla el mismo mes la sobrescribe. Las fotos de alojamientos que ya
     * no existen y aún no se han cobrado se borran.
     *
     * @return Collection<int, UsageSnapshot>
     */
    public function snapshot(Tenant $tenant, string $period): Collection
    {
        DirectoryTenant::findOrFail($tenant->id);
        $properties = $this->properties($tenant);

        $snapshots = $properties->map(fn (array $p) => UsageSnapshot::updateOrCreate(
            ['tenant_id' => $tenant->id, 'period' => $period, 'property_id' => $p['id']],
            [
                'property_name' => $p['name'],
                'billable_units' => $p['units'],
                'properties' => 1,
                'price_list' => $p['quote']->priceList,
                'billing_cycle' => $p['quote']->cycle,
                'monthly_amount' => $p['quote']->monthly,
                'quote' => $p['quote']->toArray(),
                'cell_id' => config('cells.id'),
            ],
        ));

        UsageSnapshot::where('tenant_id', $tenant->id)->where('period', $period)
            ->whereNotIn('property_id', $properties->pluck('id'))
            ->whereNotIn('id', SubscriptionCharge::where('tenant_id', $tenant->id)->where('period', $period)->select('usage_snapshot_id'))
            ->delete();

        return $snapshots->values();
    }
}
