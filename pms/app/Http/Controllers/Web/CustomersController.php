<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Customers;
use App\Modules\Customers\Models\Customer;
use App\Modules\Properties\PropertyAccess;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Clientes: buscador, ficha con historial de estancias, preferencias, notas
 * internas, VIP y lista negra, y fusión de duplicados. Quien solo ve algunos
 * alojamientos solo ve los clientes (y las estancias) de esos alojamientos.
 */
class CustomersController extends Controller
{
    public function __construct(private Customers $customers, private PropertyAccess $access) {}

    /** Clientes visibles para el usuario. */
    private function visible(Request $request): Builder
    {
        $user = $request->user();

        return Customer::query()->when(! $user->all_properties, fn (Builder $q) => $q->whereHas('reservations',
            fn (Builder $r) => $r->whereIn('property_id', $this->access->allowedIds($user))));
    }

    private function propertyScope(Request $request): ?array
    {
        return $request->user()->all_properties ? null : $this->access->allowedIds($request->user());
    }

    private function search(Builder $q, string $term): Builder
    {
        $term = trim($term);
        if ($term === '') {
            return $q;
        }
        $like = '%'.mb_strtolower($term).'%';
        // Teléfono: por sus cifras, desde 4 (sin el prefijo de país si lo lleva).
        $digits = preg_replace('/\D+/', '', $term);
        $phone = strlen($digits) >= 4 ? substr($digits, -9) : null;

        return $q->where(fn (Builder $w) => $w->whereRaw('lower(name) like ?', [$like])->orWhere('email', 'like', $like)
            ->when($phone, fn (Builder $p) => $p->orWhere('phone_key', 'like', '%'.$phone.'%')));
    }

    public function index(Request $request): Response
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'filter' => ['nullable', 'in:vip,blocked,repeat'], 'c' => ['nullable', 'uuid'], 'nivel' => ['nullable', 'uuid']]);
        $loyalty = app(\App\Modules\Loyalty\Loyalty::class);
        $q = $this->search($this->visible($request), $f['q'] ?? '')
            ->when(($f['filter'] ?? null) === 'vip', fn ($q) => $q->where('vip', true))
            ->when(($f['filter'] ?? null) === 'blocked', fn ($q) => $q->where('blocked', true))
            ->when(($f['filter'] ?? null) === 'repeat', fn ($q) => $q->has('reservations', '>', 1))
            ->when($f['nivel'] ?? null, fn ($q, $level) => $q->where('loyalty_level_id', $level));
        $page = $q->with('loyaltyLevel')->orderBy('name')->paginate(50)->withQueryString();
        $stats = $this->customers->stats($page->pluck('id')->all(), $this->propertyScope($request));

        return Inertia::render('Customers', [
            'filters' => ['q' => $f['q'] ?? '', 'filter' => $f['filter'] ?? null, 'nivel' => $f['nivel'] ?? null],
            // Niveles del club de fidelización (si está activo), para filtrar.
            'levels' => $loyalty->enabled() ? $loyalty->levels()->map(fn ($l) => $l->toTag())->values() : [],
            'customers' => collect($page->items())->map(fn (Customer $c) => [...$c->toSummary(), ...($stats[$c->id] ?? ['stays' => 0, 'nights' => 0, 'spent' => '0.00', 'last_stay' => null, 'next_stay' => null])]),
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
            'open' => $f['c'] ?? null,
        ]);
    }

    /** Buscador del alta de reservas: nombre, email o teléfono (JSON, 8 como mucho). */
    public function lookup(Request $request): JsonResponse
    {
        $term = (string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:80']])['q'];
        $found = $this->search($this->visible($request), $term)->orderByDesc('vip')->orderBy('name')->limit(8)->get();
        $stats = $this->customers->stats($found->pluck('id')->all(), $this->propertyScope($request));

        return response()->json($found->map(fn (Customer $c) => [...$c->toSummary(), 'stays' => $stats[$c->id]['stays'] ?? 0, 'preferences' => $c->preferences]));
    }

    /** Ficha completa (JSON): datos, cifras y estancias en los alojamientos que ve el usuario. */
    public function show(Request $request, Customer $customer): JsonResponse
    {
        $this->visible($request)->whereKey($customer->id)->exists() || abort(404);
        $scope = $this->propertyScope($request);
        $history = $customer->reservations()->with('property:id,name', 'unit:id,name')
            ->when($scope !== null, fn ($q) => $q->whereIn('property_id', $scope))
            ->orderByDesc('arrival')->limit(100)->get();

        return response()->json([
            ...$customer->toSummary(),
            'preferences' => $customer->preferences,
            'notes' => $customer->notes,
            'blocked_at' => $customer->blocked_at?->toIso8601String(),
            'created_at' => $customer->created_at->toIso8601String(),
            // Club de fidelización: nivel, cifras del periodo y lo que le falta para el siguiente.
            'club' => ($club = app(\App\Modules\Loyalty\Loyalty::class)->summary($customer)) ? [...$club, 'levels' => app(\App\Modules\Loyalty\Loyalty::class)->levels()->map(fn ($l) => $l->toTag())->values()] : null,
            ...($this->customers->stats([$customer->id], $scope)[$customer->id] ?? ['stays' => 0, 'nights' => 0, 'spent' => '0.00', 'last_stay' => null, 'next_stay' => null]),
            'reservations' => $history->map(fn (Reservation $r) => [
                'id' => $r->id, 'code' => $r->code, 'arrival' => $r->arrival->toDateString(), 'departure' => $r->departure->toDateString(),
                'status' => $r->status, 'channel' => $r->channel, 'property' => $r->property?->name, 'unit' => $r->unit?->name,
                'total' => number_format((float) $r->total + (float) $r->extras, 2, '.', ''),
            ]),
        ]);
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $this->visible($request)->whereKey($customer->id)->exists() || abort(404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:32'],
            'locale' => ['nullable', 'in:es,en'],
            'country' => ['nullable', 'string', 'size:2'],
            'preferences' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'vip' => ['required', 'boolean'],
            'blocked' => ['required', 'boolean'],
            'blocked_reason' => ['nullable', 'required_if:blocked,true', 'string', 'max:200'],
        ], ['blocked_reason.required_if' => __('Indica el motivo para ponerlo en la lista negra.')]);

        $customer->fill([
            ...$data,
            'email' => Customer::normalizeEmail($data['email'] ?? null),
            'phone_key' => Customer::phoneKey($data['phone'] ?? null),
            'country' => isset($data['country']) ? strtoupper($data['country']) : null,
            'blocked_reason' => $data['blocked'] ? $data['blocked_reason'] : null,
        ]);
        if ($customer->isDirty('blocked')) {
            $customer->blocked_at = $data['blocked'] ? now() : null;
        }
        $customer->save();

        return back()->with('success', __('Ficha de :name guardada.', ['name' => $customer->name]));
    }

    /** Ficha del cliente: fijar su nivel a mano, sacarlo del club o volver al automático. */
    public function club(Request $request, Customer $customer, \App\Modules\Loyalty\Loyalty $loyalty): RedirectResponse
    {
        $this->visible($request)->whereKey($customer->id)->exists() || abort(404);
        $data = $request->validate([
            'mode' => ['required', 'in:auto,level,out'],
            'level_id' => ['nullable', 'required_if:mode,level', 'uuid', fn ($a, $v, $fail) => \App\Modules\Loyalty\Models\LoyaltyLevel::whereKey($v)->exists() || $fail(__('Ese nivel no existe.'))],
        ]);
        $loyalty->assign($customer, $data['mode'] === 'level' ? $data['level_id'] : null, $data['mode'] === 'auto');

        return back()->with('success', __('Club de :name actualizado.', ['name' => $customer->name]));
    }

    /** Une otra ficha duplicada en esta: sus reservas pasan aquí y la otra desaparece. */
    public function merge(Request $request, Customer $customer): RedirectResponse
    {
        $other = $this->visible($request)->find($request->validate(['other_id' => ['required', 'uuid', \Illuminate\Validation\Rule::notIn([$customer->id])]])['other_id']) ?? abort(404);
        $this->visible($request)->whereKey($customer->id)->exists() || abort(404);
        // Quien solo ve algunos alojamientos no puede mover reservas que no ve.
        if ($this->propertyScope($request) !== null && $other->reservations()->whereNotIn('property_id', $this->propertyScope($request))->exists()) {
            abort(403);
        }

        $this->customers->merge($customer, $other);

        return back()->with('success', __('Fichas unidas: las reservas de :other pasan a :name.', ['other' => $other->name, 'name' => $customer->name]));
    }
}
