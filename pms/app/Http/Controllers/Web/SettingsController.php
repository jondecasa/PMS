<?php

namespace App\Http\Controllers\Web;

use App\Modules\Access\Invitations;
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
use App\Modules\Properties\Models\Unit;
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
            'entities' => LegalEntity::withCount('properties')->orderBy('name')->get()->map(fn (LegalEntity $e) => [
                ...$e->toArray(),
                'invoices_count' => \App\Modules\Invoicing\Models\Invoice::where('legal_entity_id', $e->id)->count(),
                // Territorio foral que sugiere la provincia (para proponer TicketBAI).
                'suggested_territory' => \App\Modules\Invoicing\TicketBai\Territory::fromProvince($e->province),
                // La contraseña del servicio web de SES nunca sale: solo si está puesta.
                'ses_has_password' => (bool) $e->ses_ws_password,
                'ses_bookings' => $e->ses_bookings ?? 'direct',
            ]),
            'ses' => ['mode' => config('ses.mode')],
            'tbai' => ['mode' => config('ticketbai.mode'), 'territories' => \App\Modules\Invoicing\TicketBai\Territory::LABELS],
            'verifactu' => ['mode' => config('verifactu.mode')],
            'properties' => Property::with(['units' => fn ($q) => $q->withCount(['reservations as upcoming_count' => fn ($r) => $r->upcoming()]), 'units.photos'])
                ->orderBy('name')->get()
                ->map(fn (Property $p) => [
                    ...$p->only('id', 'name', 'type', 'legal_entity_id', 'ses_establishment_code', 'address', 'city', 'province', 'postal_code', 'latitude', 'longitude', 'description', 'invoice_prefix', 'auto_inspect_stayovers', 'faucets_idle_days'),
                    'units' => $p->units->map(fn (Unit $u) => [
                        ...$u->only('id', 'name', 'unit_type_id', 'base_rate', 'maintenance', 'maintenance_reason', 'housekeeping_status', 'upcoming_count'),
                        'maintenance_since' => $u->maintenance_since?->toDateString(),
                        'photos' => $u->photos->map->toPublic()->values(),
                    ]),
                ]),
            // Tarifas de cada alojamiento: recargo de fin de semana, planes y temporadas.
            'rates' => fn () => Property::orderBy('name')->get()->map(fn (Property $p) => [
                ...$p->only('id', 'name', 'weekend_percent'),
                'plans' => \App\Modules\Rates\Models\RatePlan::where('property_id', $p->id)
                    ->orderByDesc('is_default')->orderBy('sort')->orderBy('name')->get()
                    ->map(fn ($plan) => [
                        ...$plan->only('id', 'name', 'board', 'refundable', 'percent', 'per_guest', 'is_default', 'active', 'online', 'description', 'cancel_days'),
                        'reservations' => \App\Modules\Reservations\Models\Reservation::where('rate_plan_id', $plan->id)->count(),
                    ]),
            ]),
            'amenities' => collect(UnitType::AMENITIES)->map(fn ($l) => __($l)),
            // Catálogo de tipologías de la cuenta, común a todos los alojamientos.
            'unit_types' => UnitType::withCount('units')->orderBy('name')->get()
                ->map(fn (UnitType $t) => [
                    ...$t->only('id', 'name', 'capacity', 'base_rate', 'description', 'units_count', 'included_guests', 'extra_adult', 'extra_child', 'size_m2'),
                    'amenities' => $t->amenities ?? [],
                    'properties' => Unit::where('unit_type_id', $t->id)->distinct()->pluck('property_id'),
                ]),
            // Canales: conexión con Channex, correspondencias y registro de cada alojamiento.
            'channels' => fn () => ChannelsController::data(),
            // Emails al huésped de cada alojamiento.
            'guest_emails' => fn () => GuestEmailsController::data(),
            'whatsapp' => fn () => WhatsAppController::data(),
            'surveys' => fn () => SurveysController::data(),
            'loyalty' => fn () => LoyaltyController::data(),
            'mail' => fn () => MailController::data(),
            // Motor de reservas de la web de cada alojamiento.
            'booking' => fn () => BookingSettingsController::data(),
            'products' => fn () => ProductsController::data(),
            'tourist_tax' => fn () => TouristTaxController::data(),
            'users' => User::with('properties:id')->orderBy('name')->get()->map(fn (User $u) => [
                ...$u->only('id', 'name', 'email', 'role', 'all_properties', 'locale', 'two_factor_required'),
                'two_factor' => $u->two_factor_confirmed_at !== null,
                'invited_at' => Invitations::pending($u) ? $u->invited_at?->toIso8601String() : null,
                'invitation_expired' => Invitations::pending($u) && ! $u->invited_at?->gt(now()->subDays(Invitations::DAYS)),
                'property_ids' => $u->properties->pluck('id'),
            ]),
            'types' => array_map(fn ($l) => __($l), Property::TYPES),
            'roles' => collect(Roles::ROLES)->map(fn ($r) => ['label' => __($r['label']), 'description' => __($r['description'])]),
            'permissions' => collect(Roles::ROLES)->map(fn ($r, $k) => Roles::permissionsOf($k)),
            'permission_labels' => array_map(fn ($l) => __($l), Roles::PERMISSIONS),
            'subscription' => $this->subscription(),
            // Cobros a huéspedes: cuenta general de cada sociedad y, por alojamiento, su cuenta propia si la tiene.
            'payment_accounts' => LegalEntity::with(['properties' => fn ($q) => $q->orderBy('name')])->orderBy('name')->get()->map(function (LegalEntity $e) {
                $accounts = \App\Modules\Payments\Models\PaymentAccount::where('legal_entity_id', $e->id)->get();

                return [
                    'entity' => $e->only('id', 'name', 'tax_id'),
                    'account' => $this->accountData($accounts->firstWhere('property_id', null)),
                    'properties' => $e->properties->map(fn (Property $p) => [
                        'property' => $p->only('id', 'name'),
                        'account' => $this->accountData($accounts->firstWhere('property_id', $p->id)),
                    ])->values(),
                ];
            }),
            'payments_mode' => config('services.stripe.secret') ? 'stripe' : 'simulated',
        ]);
    }

    /** Datos de una cuenta de cobro para la interfaz (sin la clave de Redsys). */
    private function accountData(?\App\Modules\Payments\Models\PaymentAccount $a): ?array
    {
        return $a ? [
            ...$a->only('provider', 'status', 'stripe_account_id', 'redsys_merchant_code', 'redsys_terminal', 'environment'),
            'summary' => $a->summary(),
            'has_secret' => $a->provider === 'redsys' && $a->getRawOriginal('redsys_secret') !== null,
        ] : null;
    }

    /** Suscripción del cliente: su tarifa (la que contrató), uso actual e histórico mensual. */
    private function subscription(): array
    {
        $tenant = app(TenantContext::class)->require();
        $entry = DirectoryTenant::find($tenant->id);
        $meter = app(UsageMeter::class);
        $usage = $meter->measure($tenant);
        $list = PriceList::version($entry?->price_list);
        // Se factura por alojamiento, cada uno con su tarifa.
        $byProperty = $meter->properties($tenant);
        $sum = fn (string $field) => $byProperty->reduce(fn ($s, $p) => bcadd($s, $p['quote']->$field, 2), '0.00');

        return [
            'units' => $usage['units'],
            'properties' => $usage['properties'],
            'cycle' => $entry?->billing_cycle ?? 'monthly',
            'price_list' => $list->toArray(),
            'monthly' => $sum('monthly'),
            'by_property' => $byProperty->map(fn ($p) => [
                'id' => $p['id'], 'name' => $p['name'], 'units' => $p['units'],
                'price_list' => PriceList::version($p['price_list'])->name,
                'cycle' => $p['billing_cycle'],
                'quote' => $p['quote']->toArray(),
            ])->values(),
            'newer_price_list' => $list->version !== PriceList::currentVersion() ? PriceList::current()->toArray() : null,
            // Un mes por fila, sumando sus alojamientos.
            'history' => UsageSnapshot::where('tenant_id', $tenant->id)->orderByDesc('period')->limit(60)->get()
                ->groupBy('period')->take(12)
                ->map(fn ($g, $period) => [
                    'period' => $period,
                    'billable_units' => $g->sum('billable_units'),
                    'properties' => $g->sum('properties'),
                    'monthly_amount' => $g->reduce(fn ($s, $x) => bcadd($s, (string) $x->monthly_amount, 2), '0.00'),
                ])->values(),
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
                        ...$c->only('id', 'period', 'property_name', 'net', 'vat', 'total', 'status', 'hosted_invoice_url', 'failure_message', 'invoice_number'),
                        'status_label' => __(\App\Modules\Billing\SubscriptionCharge::STATUS[$c->status] ?? $c->status),
                    ]),
            ],
        ];
    }

    // ---------- sociedades ----------

    public function storeEntity(Request $request): RedirectResponse
    {
        LegalEntity::create($this->entityData($request));

        return back()->with('success', __('Sociedad creada.'));
    }

    public function updateEntity(Request $request, LegalEntity $entity): RedirectResponse
    {
        $entity->update($this->entityData($request, $entity));

        return back()->with('success', __('Sociedad actualizada.'));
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
            // Revisión nocturna: a las 4:00 las habitaciones ocupadas pasan a «Por revisar».
            'auto_inspect_stayovers' => ['sometimes', 'nullable', 'boolean'],
        ], ['tax_id.regex' => 'NIF/CIF no válido.']);
    }

    // ---------- alojamientos ----------

    public function storeProperty(Request $request): RedirectResponse
    {
        $p = Property::create($this->propertyData($request));

        return back()->with('success', __('Alojamiento :name creado. Añade sus tipologías y unidades.', ['name' => $p->name]));
    }

    public function updateProperty(Request $request, Property $property): RedirectResponse
    {
        $property->update($this->propertyData($request, $property));

        return back()->with('success', __('Alojamiento actualizado.'));
    }

    private function propertyData(Request $request, ?Property $property = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(array_keys(Property::TYPES))],
            'legal_entity_id' => ['required', 'uuid', $this->ownedBy(LegalEntity::class)],
            'ses_establishment_code' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            // Para Google (mapa y ficha del alojamiento).
            'postal_code' => ['nullable', 'string', 'max:10'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'description' => ['nullable', 'string', 'max:2000'],
            // Serie de facturas propia (PAJ-S2026-000001). Vacío = serie general de la sociedad.
            'invoice_prefix' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{1,6}$/', function (string $a, mixed $v, Closure $fail) use ($property) {
                if ($v && Property::whereRaw('upper(invoice_prefix) = ?', [strtoupper((string) $v)])->when($property, fn ($q) => $q->whereKeyNot($property->id))->exists()) {
                    $fail('Otro alojamiento ya usa ese prefijo.');
                }
            }],
            // Días sin alquilar a partir de los que el parte de gobernanta pide abrir los grifos (0 = nunca).
            'faucets_idle_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
        ], ['invoice_prefix.regex' => 'De 1 a 6 letras o números, sin espacios ni guiones.']);
        $data['invoice_prefix'] = ! empty($data['invoice_prefix']) ? strtoupper($data['invoice_prefix']) : null;
        foreach (['latitude', 'longitude'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] === '') {
                $data[$k] = null;
            }
        }
        if ($request->has('auto_inspect_stayovers')) {
            $data['auto_inspect_stayovers'] = $request->boolean('auto_inspect_stayovers');
        }

        return $data;
    }

    // ---------- tipologías (catálogo de la cuenta) ----------

    public function storeUnitType(Request $request): RedirectResponse
    {
        $type = UnitType::create($this->unitTypeData($request));

        return back()->with('success', __('Tipología :name creada. Ya puedes usarla en cualquier alojamiento.', ['name' => $type->name]));
    }

    public function updateUnitType(Request $request, UnitType $unitType): RedirectResponse
    {
        $unitType->update($this->unitTypeData($request, $unitType));

        return back()->with('success', __('Tipología :name actualizada.', ['name' => $unitType->name]));
    }

    public function destroyUnitType(UnitType $unitType): RedirectResponse
    {
        if ($unitType->units()->exists()) {
            return back()->with('error', __('No se puede borrar :name: la usan unidades. Cámbiales antes la tipología.', ['name' => $unitType->name]));
        }
        $unitType->delete();

        return back()->with('success', __('Tipología :name borrada.', ['name' => $unitType->name]));
    }

    private function unitTypeData(Request $request, ?UnitType $type = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', function (string $a, mixed $v, Closure $fail) use ($type) {
                if (UnitType::whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $v))])->when($type, fn ($q) => $q->whereKeyNot($type->id))->exists()) {
                    $fail('Ya tienes una tipología con ese nombre.');
                }
            }],
            'capacity' => ['required', 'integer', 'min:1', 'max:50'],
            'base_rate' => ['required', 'numeric', 'min:1', 'max:10000'],
            'description' => ['nullable', 'string', 'max:300'],
            // Personas incluidas en el precio (vacío = hasta la capacidad) y suplemento por persona de más y noche.
            'included_guests' => ['nullable', 'integer', 'min:1', 'lte:capacity'],
            'extra_adult' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'extra_child' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            // Para el motor de reservas: metros cuadrados y servicios.
            'size_m2' => ['nullable', 'integer', 'min:5', 'max:2000'],
            'amenities' => ['nullable', 'array'],
            'amenities.*' => ['string', Rule::in(array_keys(UnitType::AMENITIES))],
        ]);
        $data['amenities'] = array_values(array_unique($data['amenities'] ?? []));
        $data['extra_adult'] = $data['extra_adult'] ?? 0;
        $data['extra_child'] = $data['extra_child'] ?? 0;

        return $data;
    }

    // ---------- unidades ----------

    /** Alta de una o varias unidades de una tipología ("101, 102, 103" o "Pajar 4"). */
    public function storeUnits(Request $request, Property $property): RedirectResponse
    {
        $data = $request->validate([
            'unit_type_id' => ['required', 'uuid', $this->ownedBy(UnitType::class)],
            'names' => ['required', 'string', 'max:1000'],
            'base_rate' => ['nullable', 'numeric', 'min:1', 'max:10000'],
        ]);
        $names = collect(explode(',', $data['names']))->map(fn ($n) => trim($n))->filter()->unique()->values();
        if ($names->isEmpty() || $names->count() > 100 || $names->contains(fn ($n) => mb_strlen($n) > 60)) {
            return back()->withErrors(['names' => __('Indica entre 1 y 100 nombres (de hasta 60 caracteres) separados por comas.')]);
        }
        $taken = $property->units()->whereIn('name', $names)->pluck('name');
        if ($taken->isNotEmpty()) {
            return back()->withErrors(['names' => __('Ya existen en este alojamiento: :names.', ['names' => $taken->join(', ')])]);
        }

        DB::transaction(function () use ($property, $data, $names) {
            $sort = (int) $property->units()->max('sort');
            foreach ($names as $name) {
                $property->units()->create([
                    'unit_type_id' => $data['unit_type_id'], 'name' => $name, 'sort' => ++$sort, 'base_rate' => $data['base_rate'] ?? null,
                ]);
            }
        });

        return back()->with('success', $names->count() === 1 ? __('Unidad :name añadida a :property.', ['name' => $names[0], 'property' => $property->name]) : __(':n unidades añadidas a :property.', ['n' => $names->count(), 'property' => $property->name]));
    }

    public function updateUnit(Request $request, Unit $unit): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', function (string $a, mixed $v, Closure $fail) use ($unit) {
                if (Unit::where('property_id', $unit->property_id)->where('name', trim((string) $v))->whereKeyNot($unit->id)->exists()) {
                    $fail('Ya hay otra unidad con ese nombre en este alojamiento.');
                }
            }],
            'unit_type_id' => ['required', 'uuid', $this->ownedBy(UnitType::class)],
            'base_rate' => ['nullable', 'numeric', 'min:1', 'max:10000'],
        ]);
        $unit->update([...$data, 'name' => trim($data['name']), 'base_rate' => $data['base_rate'] ?? null]);

        return back()->with('success', __('Unidad :name actualizada.', ['name' => $unit->name]));
    }

    /** Poner o quitar una unidad de mantenimiento. En mantenimiento no admite reservas nuevas. */
    public function unitMaintenance(Request $request, Unit $unit): RedirectResponse
    {
        $data = $request->validate([
            'maintenance' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        if (! $data['maintenance']) {
            $unit->update(['maintenance' => false, 'maintenance_reason' => null, 'maintenance_since' => null]);

            return back()->with('success', __(':name vuelve a estar disponible para reservar.', ['name' => $unit->name]));
        }

        $unit->update(['maintenance' => true, 'maintenance_reason' => $data['reason'] ?? null, 'maintenance_since' => $unit->maintenance_since ?? now()]);
        $upcoming = $unit->reservations()->upcoming()->count();

        return back()->with('success', __(':name en mantenimiento: no admite reservas nuevas.', ['name' => $unit->name]).($upcoming
            ? ' '.trans_choice('Ojo: tiene :count reserva pendiente; muévela desde el planning.|Ojo: tiene :count reservas pendientes; muévelas desde el planning.', $upcoming)
            : ''));
    }

    /** Subir o bajar una unidad en el orden del planning. */
    public function moveUnit(Request $request, Unit $unit): RedirectResponse
    {
        $dir = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];

        DB::transaction(function () use ($unit, $dir) {
            $ids = Unit::where('property_id', $unit->property_id)->orderBy('sort')->orderBy('name')->lockForUpdate()->pluck('id')->all();
            $i = array_search($unit->id, $ids, true);
            $j = $dir === 'up' ? $i - 1 : $i + 1;
            if ($j < 0 || $j >= count($ids)) {
                return;
            }
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            foreach ($ids as $pos => $id) {
                Unit::whereKey($id)->update(['sort' => $pos + 1]);
            }
        });

        return back();
    }

    /** Borrar una unidad que nunca ha tenido reservas. Si ya tuvo, se deja en mantenimiento. */
    public function destroyUnit(Unit $unit): RedirectResponse
    {
        if ($unit->reservations()->exists()) {
            return back()->with('error', __(':name tiene reservas en su historial y no se puede borrar. Ponla en mantenimiento para que no admita reservas.', ['name' => $unit->name]));
        }
        app(\App\Modules\Properties\Photos\UnitPhotos::class)->deleteAll($unit);
        $unit->delete();

        return back()->with('success', __('Unidad :name borrada.', ['name' => $unit->name]));
    }

    // ---------- equipo ----------

    /**
     * Alta de un usuario: por defecto se le invita por email para que elija su
     * contraseña; si el administrador pone una, se crea ya con ella.
     */
    public function storeUser(Request $request, Invitations $invitations): RedirectResponse
    {
        $data = $this->userData($request, null);
        $invite = empty($data['password']);
        $user = DB::transaction(function () use ($data, $invite, $request) {
            $user = new User([
                'name' => $data['name'], 'email' => $data['email'],
                'role' => $data['role'], 'all_properties' => $data['all_properties'], 'locale' => $data['locale'] ?? null,
            ]);
            $invite ? Invitations::prepare($user, $request->user()) : $user->password = $data['password'];
            $user->forceFill(['two_factor_required' => $data['two_factor_required'] ?? false])->save();
            $user->syncProperties($data['all_properties'] ? [] : $data['property_ids']);

            return $user;
        });

        if (! $invite) {
            return back()->with('success', __('Usuario :email creado.', ['email' => $data['email']]));
        }

        return $this->sendInvitation($invitations, $user, $request->user());
    }

    public function resendInvitation(Request $request, Invitations $invitations, User $user): RedirectResponse
    {
        if (! Invitations::pending($user)) {
            return back()->with('error', __(':name ya ha aceptado la invitación.', ['name' => $user->name]));
        }

        return $this->sendInvitation($invitations, $user, $request->user());
    }

    /** Cancela una invitación sin aceptar: el usuario se borra (nunca ha entrado). */
    public function cancelInvitation(User $user): RedirectResponse
    {
        if (! Invitations::pending($user)) {
            return back()->with('error', __(':name ya ha aceptado la invitación: para quitarle el acceso, cambia sus alojamientos.', ['name' => $user->name]));
        }
        $user->delete();

        return back()->with('success', __('Invitación a :email cancelada.', ['email' => $user->email]));
    }

    private function sendInvitation(Invitations $invitations, User $user, User $by): RedirectResponse
    {
        try {
            $invitations->send($user, $by);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', __('No se ha podido enviar el email a :email. Revisa la dirección y pulsa «Reenviar invitación».', ['email' => $user->email]));
        }

        return back()->with('success', __('Invitación enviada a :email. El enlace caduca en :days días.', ['email' => $user->email, 'days' => Invitations::DAYS]));
    }

    /** Quita el doble factor a un usuario (móvil perdido y sin códigos de recuperación). */
    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        // El propio, desde su perfil y con su contraseña.
        if ($user->is($request->user())) {
            return back()->with('error', __('Tu propio doble factor se quita desde tu perfil.'));
        }
        app(\App\Modules\Security\TwoFactor::class)->disable($user);
        app(\App\Modules\Activity\Activity::class)->auth('two_factor_reset', $request->user(), [], $user);

        return back()->with('success', __('Doble factor de :name quitado: tendrá que volver a activarlo.', ['name' => $user->name]));
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        $data = $this->userData($request, $user);

        // Siempre debe quedar al menos un administrador.
        $stillAdmin = $data['role'] === 'propietario' && $data['all_properties'];
        if ($user->isAdmin() && ! $stillAdmin && User::where('role', 'propietario')->where('all_properties', true)->count() <= 1) {
            return back()->with('error', __('Debe quedar al menos un propietario con acceso a todos los alojamientos.'));
        }

        DB::transaction(function () use ($user, $data) {
            $user->fill(['name' => $data['name'], 'email' => $data['email'], 'role' => $data['role'], 'all_properties' => $data['all_properties'], 'locale' => array_key_exists('locale', $data) ? $data['locale'] : $user->locale]);
            $user->two_factor_required = $data['two_factor_required'] ?? $user->two_factor_required;
            if (! empty($data['password'])) {
                $user->password = $data['password'];
                $user->invitation_hash = null; // con contraseña puesta, la invitación sobra
            }
            $user->save();
            $user->syncProperties($data['all_properties'] ? [] : $data['property_ids']);
        });

        return back()->with('success', __('Accesos de :name actualizados.', ['name' => $user->name]));
    }

    private function userData(Request $request, ?User $user): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', $this->uniqueInTenant('users', 'email', $user?->id)],
            // Vacía al crear: se le invita por email para que elija la suya.
            'password' => ['nullable', 'string', 'min:10', 'max:100'],
            'role' => ['required', Rule::in(array_keys(Roles::ROLES))],
            'locale' => ['nullable', Rule::in(\App\Support\Locale::SUPPORTED)],
            'all_properties' => ['required', 'boolean'],
            'two_factor_required' => ['sometimes', 'boolean'],
            'property_ids' => ['array'],
            'property_ids.*' => ['uuid', $this->ownedBy(Property::class)],
        ]);
        $data['property_ids'] ??= [];
        // El propietario administra todos sus alojamientos.
        if ($data['role'] === 'propietario') {
            $data['all_properties'] = true;
        }
        if (! $data['all_properties'] && $data['property_ids'] === []) {
            abort(back()->withErrors(['property_ids' => __('Elige al menos un alojamiento o «todos».')])->withInput());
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
