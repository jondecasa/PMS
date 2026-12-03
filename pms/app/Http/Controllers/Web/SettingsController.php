<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Directory\Models\DirectoryTenant;
use App\Modules\Access\Roles;
use App\Modules\Billing\PriceList;
use App\Modules\Billing\UsageMeter;
use App\Modules\Billing\UsageSnapshot;
use App\Tenancy\TenantContext;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\UnitType;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuración del cliente (solo administradores): sociedades fiscales,
 * alojamientos con sus unidades y equipo con acceso por alojamiento.
 */
class SettingsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Settings', [
            'entities' => LegalEntity::withCount('properties')->orderBy('name')->get(),
            'properties' => Property::with(['unitTypes' => fn ($q) => $q->orderBy('base_rate'), 'unitTypes.units' => fn ($q) => $q->orderBy('sort')])
                ->orderBy('name')->get()
                ->map(fn (Property $p) => [
                    ...$p->only('id', 'name', 'type', 'legal_entity_id', 'ses_establishment_code', 'address', 'city', 'province'),
                    'unit_types' => $p->unitTypes->map(fn ($t) => [
                        ...$t->only('id', 'name', 'capacity', 'base_rate'),
                        'units' => $t->units->pluck('name'),
                    ]),
                ]),
            'users' => User::with('properties:id')->orderBy('name')->get()->map(fn (User $u) => [
                ...$u->only('id', 'name', 'email', 'role', 'all_properties'),
                'property_ids' => $u->properties->pluck('id'),
            ]),
            'types' => Property::TYPES,
            'roles' => collect(Roles::ROLES)->map(fn ($r) => ['label' => $r['label'], 'description' => $r['description']]),
            'permissions' => collect(Roles::ROLES)->map(fn ($r, $k) => Roles::permissionsOf($k)),
            'permission_labels' => Roles::PERMISSIONS,
            'subscription' => $this->subscription(),
            // Cobros a huéspedes: cuenta de cobro por sociedad (sin la clave de Redsys).
            'payment_accounts' => LegalEntity::orderBy('name')->get()->map(function (LegalEntity $e) {
                $a = \App\Modules\Payments\Models\PaymentAccount::where('legal_entity_id', $e->id)->first();

                return [
                    'entity' => $e->only('id', 'name', 'tax_id'),
                    'account' => $a ? [
                        ...$a->only('provider', 'status', 'stripe_account_id', 'redsys_merchant_code', 'redsys_terminal', 'environment'),
                        'summary' => $a->summary(),
                        'has_secret' => $a->provider === 'redsys' && $a->getRawOriginal('redsys_secret') !== null,
                    ] : null,
                ];
            }),
            'payments_mode' => config('services.stripe.secret') ? 'stripe' : 'simulated',
        ]);
    }

    /** Suscripción del cliente: su tarifa (la que contrató), uso actual e histórico mensual. */
    private function subscription(): array
    {
        $tenant = app(TenantContext::class)->require();
        $entry = DirectoryTenant::find($tenant->id);
        $meter = app(UsageMeter::class);
        $usage = $meter->measure($tenant);
        $list = PriceList::version($entry?->price_list);

        return [
            'units' => $usage['units'],
            'properties' => $usage['properties'],
            'cycle' => $entry?->billing_cycle ?? 'monthly',
            'price_list' => $list->toArray(),
            'quote' => $list->quote($usage['units'])->toArray(),
            'annual' => $list->quote($usage['units'], 'annual')->toArray(),
            'newer_price_list' => $list->version !== config('billing.current') ? PriceList::current()->toArray() : null,
            'history' => UsageSnapshot::where('tenant_id', $tenant->id)->orderByDesc('period')->limit(12)
                ->get(['period', 'billable_units', 'properties', 'monthly_amount', 'price_list']),
            'billing' => [
                'mode' => app(\App\Modules\Billing\SubscriptionBilling::class)->mode(),
                'status' => $entry?->billing_status ?? 'no_method',
                'payment_method' => $entry?->payment_method,
                'email' => $entry?->billing_email,
                // Datos con los que se emitirá la factura (los suyos o, si no, los de su primera sociedad).
                'details' => $entry ? [
                    ...app(\App\Modules\Billing\PlatformInvoicer::class)->customerData($entry),
                    'custom' => (bool) $entry->billing_tax_id,
                ] : null,
                'charges' => \App\Modules\Billing\SubscriptionCharge::where('tenant_id', $tenant->id)->orderByDesc('period')->limit(12)->get()
                    ->map(fn ($c) => [
                        ...$c->only('id', 'period', 'net', 'vat', 'total', 'status', 'hosted_invoice_url', 'failure_message', 'invoice_number'),
                        'status_label' => \App\Modules\Billing\SubscriptionCharge::STATUS[$c->status] ?? $c->status,
                    ]),
            ],
        ];
    }

    // ---------- sociedades ----------

    public function storeEntity(Request $request): RedirectResponse
    {
        LegalEntity::create($this->entityData($request));

        return back()->with('success', 'Sociedad creada.');
    }

    public function updateEntity(Request $request, LegalEntity $entity): RedirectResponse
    {
        $entity->update($this->entityData($request, $entity));

        return back()->with('success', 'Sociedad actualizada.');
    }

    private function entityData(Request $request, ?LegalEntity $entity = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'tax_id' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9]{8,10}$/i', $this->uniqueInTenant('legal_entities', 'tax_id', $entity?->id)],
            'address' => ['nullable', 'string', 'max:200'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
        ], ['tax_id.regex' => 'NIF/CIF no válido.']);
    }

    // ---------- alojamientos ----------

    public function storeProperty(Request $request): RedirectResponse
    {
        $p = Property::create($this->propertyData($request));

        return back()->with('success', "Alojamiento {$p->name} creado. Añade sus tipologías y unidades.");
    }

    public function updateProperty(Request $request, Property $property): RedirectResponse
    {
        $property->update($this->propertyData($request));

        return back()->with('success', 'Alojamiento actualizado.');
    }

    private function propertyData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(array_keys(Property::TYPES))],
            'legal_entity_id' => ['required', 'uuid', $this->ownedBy(LegalEntity::class)],
            'ses_establishment_code' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
        ]);
    }

    public function storeUnitType(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'capacity' => ['required', 'integer', 'min:1', 'max:50'],
            'base_rate' => ['required', 'numeric', 'min:1', 'max:10000'],
            'units' => ['required', 'string', 'max:1000'], // nombres separados por comas
        ]);
        $names = collect(explode(',', $data['units']))->map(fn ($n) => trim($n))->filter()->unique()->values();
        if ($names->isEmpty() || $names->count() > 100) {
            return back()->withErrors(['units' => 'Indica entre 1 y 100 unidades separadas por comas.']);
        }

        DB::transaction(function () use ($property, $data, $names) {
            $type = $property->unitTypes()->create(['name' => $data['name'], 'capacity' => $data['capacity'], 'base_rate' => $data['base_rate']]);
            $sort = (int) $property->units()->max('sort');
            foreach ($names as $name) {
                $property->units()->create(['unit_type_id' => $type->id, 'name' => $name, 'sort' => ++$sort]);
            }
        });

        return back()->with('success', "Tipología {$data['name']} con {$names->count()} unidades añadida a {$property->name}.");
    }

    // ---------- equipo ----------

    public function storeUser(Request $request): RedirectResponse
    {
        $data = $this->userData($request, null);
        DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'],
                'role' => $data['role'], 'all_properties' => $data['all_properties'],
            ]);
            $user->syncProperties($data['all_properties'] ? [] : $data['property_ids']);
        });

        return back()->with('success', "Usuario {$data['email']} creado.");
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        $data = $this->userData($request, $user);

        // Siempre debe quedar al menos un administrador.
        $stillAdmin = $data['role'] === 'propietario' && $data['all_properties'];
        if ($user->isAdmin() && ! $stillAdmin && User::where('role', 'propietario')->where('all_properties', true)->count() <= 1) {
            return back()->with('error', 'Debe quedar al menos un propietario con acceso a todos los alojamientos.');
        }

        DB::transaction(function () use ($user, $data) {
            $user->fill(['name' => $data['name'], 'email' => $data['email'], 'role' => $data['role'], 'all_properties' => $data['all_properties']]);
            if (! empty($data['password'])) {
                $user->password = $data['password'];
            }
            $user->save();
            $user->syncProperties($data['all_properties'] ? [] : $data['property_ids']);
        });

        return back()->with('success', "Accesos de {$user->name} actualizados.");
    }

    private function userData(Request $request, ?User $user): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', $this->uniqueInTenant('users', 'email', $user?->id)],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:10', 'max:100'],
            'role' => ['required', Rule::in(array_keys(Roles::ROLES))],
            'all_properties' => ['required', 'boolean'],
            'property_ids' => ['array'],
            'property_ids.*' => ['uuid', $this->ownedBy(Property::class)],
        ]);
        $data['property_ids'] ??= [];
        // El propietario administra todos sus alojamientos.
        if ($data['role'] === 'propietario') {
            $data['all_properties'] = true;
        }
        if (! $data['all_properties'] && $data['property_ids'] === []) {
            abort(back()->withErrors(['property_ids' => 'Elige al menos un alojamiento o «todos».'])->withInput());
        }

        return $data;
    }

    // ---------- reglas que respetan el cliente ----------

    /** El id debe existir DENTRO del cliente (con su scope), no en toda la tabla. */
    private function ownedBy(string $model): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model) {
            if (! $model::whereKey($value)->exists()) {
                $fail('No existe.');
            }
        };
    }

    /** Único dentro del cliente (la tabla tiene índice único (tenant_id, columna)). */
    private function uniqueInTenant(string $table, string $column, int|string|null $ignoreId): Closure
    {
        $model = ['legal_entities' => LegalEntity::class, 'users' => User::class][$table];

        return function (string $attribute, mixed $value, Closure $fail) use ($model, $column, $ignoreId) {
            if ($model::where($column, $value)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
                $fail('Ya existe en tu cuenta.');
            }
        };
    }
}
