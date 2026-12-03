<?php

namespace App\Modules\Billing;

use App\Directory\Models\DirectoryTenant;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Gestión de tarifas desde la sección Plataforma. Reglas:
 * - una tarifa no se edita una vez creada (los clientes conservan la suya);
 * - solo una es la vigente, la que contratan los clientes nuevos;
 * - se puede borrar una tarifa que no es la vigente ni la usa nadie.
 */
class PriceLists
{
    /** Ejemplos de precio que se enseñan con cada tarifa. */
    public const EXAMPLES = [5, 10, 20, 40, 80, 150];

    /** @return array<int, array<string, mixed>> todas, la vigente primero y luego de la más nueva a la más antigua */
    public function all(): array
    {
        $usage = DirectoryTenant::where('slug', '!=', config('billing.issuer.tenant'))
            ->selectRaw('price_list, count(*) as n')->groupBy('price_list')->pluck('n', 'price_list');

        return StoredPriceList::orderByDesc('is_current')->orderByDesc('created_at')->orderByDesc('version')->get()
            ->map(function (StoredPriceList $s) use ($usage) {
                $list = PriceList::fromDefinition($s->version, $s->definition());

                return [
                    ...$list->toArray(),
                    'linear' => $s->linear,
                    'is_current' => $s->is_current,
                    'clients' => (int) ($usage[$s->version] ?? 0),
                    'created_at' => $s->created_at?->toDateString(),
                    'examples' => array_map(fn ($n) => ['units' => $n, 'monthly' => $list->quote($n)->monthly, 'per_unit' => $list->quote($n)->perUnit], self::EXAMPLES),
                ];
            })->all();
    }

    /**
     * Crea una tarifa nueva (sin hacerla vigente).
     *
     * @param  array{version: string, name: string, base_fee: string, floor_per_unit: string, linear?: array|null, tiers?: array|null, annual_discount: string, vat_rate: string}  $data
     *
     * @throws InvalidArgumentException si la escala no cumple las reglas de PriceList
     */
    public function create(array $data): StoredPriceList
    {
        $definition = [
            'name' => $data['name'],
            'currency' => 'EUR',
            'base_fee' => $data['base_fee'],
            'floor_per_unit' => $data['floor_per_unit'],
            'annual_discount' => $data['annual_discount'],
            'vat_rate' => $data['vat_rate'],
            ...(! empty($data['linear']) ? ['linear' => $data['linear']] : ['tiers' => $data['tiers'] ?? []]),
        ];
        PriceList::fromDefinition($data['version'], $definition); // valida antes de guardar

        return StoredPriceList::create(['version' => $data['version'], ...$definition, 'is_current' => false]);
    }

    /** La hace vigente: los clientes nuevos contratarán con ella. Los actuales no cambian. */
    public function makeCurrent(string $version): void
    {
        $list = StoredPriceList::findOrFail($version);
        DB::connection('directory')->transaction(function () use ($list) {
            StoredPriceList::where('is_current', true)->update(['is_current' => false]);
            $list->forceFill(['is_current' => true])->save();
        });
    }

    public function delete(string $version): void
    {
        $list = StoredPriceList::findOrFail($version);
        if ($list->is_current) {
            throw new InvalidArgumentException(__('No se puede borrar la tarifa vigente.'));
        }
        if (DirectoryTenant::where('price_list', $version)->exists() || UsageSnapshot::where('price_list', $version)->exists()) {
            throw new InvalidArgumentException(__('No se puede borrar: hay clientes que la tienen o la han tenido.'));
        }
        $list->delete();
    }
}
