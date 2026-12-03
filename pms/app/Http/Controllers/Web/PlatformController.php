<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Billing\PriceList;
use App\Modules\Billing\PriceLists;
use App\Modules\Billing\StoredPriceList;
use App\Modules\Billing\SubscriptionCharge;
use App\Modules\Platform\Clients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Sección «Plataforma»: solo en la cuenta de Kaku (la que factura la
 * suscripción) y solo para sus administradores. Clientes, cobros y tarifas.
 */
class PlatformController extends Controller
{
    public function __construct(private Clients $clients, private PriceLists $lists) {}

    public function index(): Response
    {
        return Inertia::render('Platform/Index', [
            ...$this->clients->overview(),
            'current_price_list' => PriceList::currentVersion(),
        ]);
    }

    public function show(string $client): Response
    {
        $t = $this->clients->find($client);

        return Inertia::render('Platform/Client', [
            'client' => $this->clients->detail($t),
            'price_lists' => StoredPriceList::orderByDesc('is_current')->orderByDesc('created_at')->get(['version', 'name', 'is_current']),
            'types' => array_map(fn ($l) => __($l), \App\Modules\Properties\Models\Property::TYPES),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:160'],
        ], ['slug.regex' => __('Solo minúsculas, números y guiones (será su subdominio).')]);

        try {
            $r = $this->clients->create($data['name'], $data['slug'] ?: null, $data['owner_name'], $data['owner_email']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['slug' => __('Ese identificador no vale o ya existe. Prueba con otro.')]);
        }

        return redirect("/plataforma/clientes/{$r['tenant']->id}")
            ->with('success', __('Cliente dado de alta.'))
            ->with('credentials', $r['password'] ? ['email' => strtolower($data['owner_email']), 'password' => $r['password'], 'slug' => $r['tenant']->slug] : null);
    }

    public function status(Request $request, string $client): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,suspended']]);
        $this->clients->setStatus($this->clients->find($client), $data['status']);

        return back()->with('success', $data['status'] === 'suspended' ? __('Cuenta suspendida.') : __('Cuenta reactivada.'));
    }

    public function plan(Request $request, string $client): RedirectResponse
    {
        $data = $request->validate([
            'price_list' => ['required', Rule::exists('directory.price_lists', 'version')],
            'billing_cycle' => ['required', 'in:monthly,annual'],
        ]);
        $this->clients->changePlan($this->clients->find($client), $data['price_list'], $data['billing_cycle']);

        return back()->with('success', __('Tarifa del cliente cambiada. Se aplica desde la próxima foto mensual.'));
    }

    /** Alta de un alojamiento del cliente, con su tarifa (se le facturará aparte). */
    public function storeProperty(Request $request, string $client): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(array_keys(\App\Modules\Properties\Models\Property::TYPES))],
            'city' => ['nullable', 'string', 'max:100'],
            'legal_entity_id' => ['nullable', 'uuid'],
            'entity_name' => ['required_without:legal_entity_id', 'nullable', 'string', 'max:160'],
            'entity_tax_id' => ['nullable', 'string', 'max:20'],
            'price_list' => ['nullable', Rule::exists('directory.price_lists', 'version')],
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
        ], ['entity_name.required_without' => __('Elige una sociedad o escribe el nombre de una nueva.')]);

        try {
            $p = $this->clients->createProperty($this->clients->find($client), $data);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            throw ValidationException::withMessages(['legal_entity_id' => __('Esa sociedad no es de este cliente.')]);
        }

        return back()->with('success', __('Alojamiento :name dado de alta. Desde el mes que viene se le factura aparte.', ['name' => $p->name]));
    }

    /** Tarifa propia de un alojamiento del cliente (vacía = la por defecto del cliente). */
    public function propertyPlan(Request $request, string $client, string $property): RedirectResponse
    {
        $data = $request->validate([
            'price_list' => ['nullable', Rule::exists('directory.price_lists', 'version')],
            'billing_cycle' => ['nullable', 'in:monthly,annual'],
        ]);

        try {
            $this->clients->setPropertyPlan($this->clients->find($client), $property, $data['price_list'] ?? null, $data['billing_cycle'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Tarifa del alojamiento cambiada. Se aplica desde la próxima foto mensual.'));
    }

    public function css(Request $request, string $client): RedirectResponse
    {
        $data = $request->validate(['booking_css' => ['nullable', 'string', 'max:20000']]);
        $this->clients->setBookingCss($this->clients->find($client), $data['booking_css'] ?? null);

        return back()->with('success', __('Estilo del motor de reservas guardado.'));
    }

    public function retry(SubscriptionCharge $charge): RedirectResponse
    {
        $this->clients->find($charge->tenant_id); // solo cobros de clientes
        try {
            $c = $this->clients->retry($charge);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with($c->status === 'paid' ? 'success' : 'error', $c->status === 'paid'
            ? __('Cobro realizado.')
            : __('No se ha podido cobrar: :reason', ['reason' => $c->failure_message ?? $c->invoice_error ?? __(SubscriptionCharge::STATUS[$c->status] ?? $c->status)]));
    }

    public function priceLists(): Response
    {
        return Inertia::render('Platform/PriceLists', ['price_lists' => $this->lists->all()]);
    }

    public function storePriceList(Request $request): RedirectResponse
    {
        $money = ['required', 'numeric', 'min:0', 'max:9999'];
        $data = $request->validate([
            'version' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('directory.price_lists', 'version')],
            'name' => ['required', 'string', 'max:120'],
            'base_fee' => $money,
            'floor_per_unit' => $money,
            'mode' => ['required', 'in:linear,tiers'],
            'linear.first' => ['required_if:mode,linear', 'nullable', 'numeric', 'min:0', 'max:9999'],
            'linear.last' => ['required_if:mode,linear', 'nullable', 'numeric', 'min:0', 'max:9999'],
            'linear.until_unit' => ['required_if:mode,linear', 'nullable', 'integer', 'min:2', 'max:10000'],
            'tiers' => ['required_if:mode,tiers', 'array', 'max:50'],
            'tiers.*.up_to' => ['nullable', 'integer', 'min:1'],
            'tiers.*.price' => ['required', 'numeric', 'min:0', 'max:9999'],
            'annual_discount' => ['required', 'numeric', 'min:0', 'max:50'], // en %
            'vat_rate' => ['required', 'numeric', 'min:0', 'max:50'],
        ], ['version.regex' => __('Solo letras, números, puntos y guiones.')]);

        $m = fn ($v) => number_format((float) $v, 2, '.', '');
        try {
            $this->lists->create([
                'version' => $data['version'],
                'name' => $data['name'],
                'base_fee' => $m($data['base_fee']),
                'floor_per_unit' => $m($data['floor_per_unit']),
                'linear' => $data['mode'] === 'linear'
                    ? ['first' => $m($data['linear']['first']), 'last' => $m($data['linear']['last']), 'until_unit' => (int) $data['linear']['until_unit']]
                    : null,
                'tiers' => $data['mode'] === 'tiers'
                    ? array_map(fn ($t) => [isset($t['up_to']) ? (int) $t['up_to'] : null, $m($t['price'])], array_values($data['tiers']))
                    : null,
                'annual_discount' => number_format((float) $data['annual_discount'] / 100, 4, '.', ''),
                'vat_rate' => $m($data['vat_rate']),
            ]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['scale' => __('La escala no es válida: los tramos tienen que ir de menos a más unidades, el último sin límite, sin que el precio suba ni baje del suelo.')]);
        }

        return back()->with('success', __('Tarifa creada. Hazla vigente cuando quieras que la contraten los clientes nuevos.'));
    }

    public function currentPriceList(string $version): RedirectResponse
    {
        $this->lists->makeCurrent($version);

        return back()->with('success', __('Tarifa vigente cambiada. Los clientes actuales conservan la suya.'));
    }

    public function destroyPriceList(string $version): RedirectResponse
    {
        try {
            $this->lists->delete($version);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Tarifa borrada.'));
    }
}
