<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Products\Models\Product;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Models\Charge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Configuración → Productos: el catálogo de extras de cada alojamiento. Lo
 * que se carga en la ficha copia nombre y precio, así que editar o borrar un
 * producto nunca cambia cargos ni facturas hechos.
 */
class ProductsController extends Controller
{
    public const MAX_PER_PROPERTY = 60;

    public static function data(): array
    {
        $products = Product::orderBy('sort')->orderBy('name')->get()->groupBy('property_id');

        return [
            'pricing' => array_map(fn ($l) => __($l), Product::PRICING),
            'meals' => array_map(fn ($l) => __($l), Product::MEALS),
            'properties' => Property::orderBy('name')->get(['id', 'name'])->map(fn (Property $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'products' => ($products[$p->id] ?? collect())->map->toPublic()->values(),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        // Precio con coma decimal, como se escribe en España.
        $request->merge(['price' => str_replace(',', '.', (string) $request->input('price'))]);

        return $request->validate($this->rules(), [], [
            'name' => __('nombre'), 'price' => __('precio'), 'pricing' => __('forma de cobro'), 'category' => __('categoría'),
        ]);
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'category' => ['required', Rule::in(array_keys(Charge::CATEGORIES))],
            'price' => ['required', 'numeric', 'min:0.01', 'max:10000'],
            'pricing' => ['required', Rule::in(array_keys(Product::PRICING))],
            'active' => ['required', 'boolean'],
            'online' => ['required', 'boolean'],
            'meal' => ['nullable', Rule::in(array_keys(Product::MEALS))],
        ];
    }

    public function store(Request $request, Property $property): RedirectResponse
    {
        $data = $this->validated($request);
        if (Product::where('property_id', $property->id)->count() >= self::MAX_PER_PROPERTY) {
            return back()->withErrors(['name' => __('Como mucho :n productos por alojamiento.', ['n' => self::MAX_PER_PROPERTY])]);
        }

        Product::create([...$data, 'property_id' => $property->id, 'sort' => ($last = Product::where('property_id', $property->id)->max('sort')) === null ? 0 : $last + 1]);

        return back()->with('success', __('Producto añadido: :name.', ['name' => $data['name']]));
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $product->update($this->validated($request));

        return back()->with('success', __('Producto guardado: :name.', ['name' => $product->name]));
    }

    /** Sube o baja un puesto en la lista (el orden de los botones y de la web). */
    public function move(Request $request, Product $product): RedirectResponse
    {
        $dir = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];
        DB::transaction(function () use ($product, $dir) {
            $list = Product::where('property_id', $product->property_id)->orderBy('sort')->orderBy('name')->lockForUpdate()->get()->values();
            $i = $list->search(fn ($p) => $p->id === $product->id);
            $j = $dir === 'up' ? $i - 1 : $i + 1;
            if ($i === false || ! isset($list[$j])) {
                return;
            }
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            $list->each(fn (Product $p, int $n) => $p->sort === $n ?: $p->forceFill(['sort' => $n])->save());
        });

        return back();
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->delete();

        return back()->with('success', __('Producto borrado: :name. Los cargos ya hechos no cambian.', ['name' => $product->name]));
    }
}
