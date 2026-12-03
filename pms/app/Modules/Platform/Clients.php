<?php

namespace App\Modules\Platform;

use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\CellClient;
use App\Directory\Services\CellRouter;
use App\Directory\Services\TenantProvisioner;
use App\Models\User;
use App\Modules\Billing\PlatformInvoicer;
use App\Modules\Billing\PriceList;
use App\Modules\Billing\SubscriptionBilling;
use App\Modules\Billing\SubscriptionCharge;
use App\Modules\Billing\UsageMeter;
use App\Modules\Billing\UsageSnapshot;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Los clientes de Kaku vistos desde la cuenta de la plataforma: quién paga
 * qué, cómo van sus cobros, y las acciones comerciales (alta, suspensión,
 * cambio de tarifa, reintentar un cobro). Todo sale del directorio; de la
 * celda de cada cliente solo se lee su uso si vive en esta misma celda.
 */
class Clients
{
    public function __construct(
        private CellClient $cells,
        private CellRouter $router,
        private TenantContext $context,
    ) {}

    /** Clientes (sin la propia plataforma). */
    private function query()
    {
        return DirectoryTenant::where('slug', '!=', config('billing.issuer.tenant'));
    }

    /** @return array{summary: array<string, mixed>, clients: Collection} */
    public function overview(): array
    {
        $clients = $this->query()->orderBy('name')->get();
        $ids = $clients->pluck('id');

        // Última foto de uso y último cobro de cada cliente.
        $snapshots = UsageSnapshot::whereIn('id', UsageSnapshot::whereIn('tenant_id', $ids)->selectRaw('max(id)')->groupBy('tenant_id'))
            ->get()->keyBy('tenant_id');
        $charges = SubscriptionCharge::whereIn('id', SubscriptionCharge::whereIn('tenant_id', $ids)->selectRaw('max(id)')->groupBy('tenant_id'))
            ->get()->keyBy('tenant_id');
        $failed = SubscriptionCharge::whereIn('tenant_id', $ids)->where('status', 'failed')->selectRaw('tenant_id, count(*) as n')->groupBy('tenant_id')->pluck('n', 'tenant_id');

        $rows = $clients->map(fn (DirectoryTenant $t) => [
            ...$t->only('id', 'slug', 'name', 'status', 'price_list', 'billing_cycle', 'billing_status', 'payment_method'),
            'created_at' => $t->created_at?->toDateString(),
            'units' => $snapshots[$t->id]->billable_units ?? null,
            'monthly' => isset($snapshots[$t->id]) ? (string) $snapshots[$t->id]->monthly_amount : null,
            'last_period' => $snapshots[$t->id]->period ?? null,
            'last_charge' => isset($charges[$t->id]) ? $charges[$t->id]->only('period', 'status', 'total') : null,
            'failed_charges' => (int) ($failed[$t->id] ?? 0),
        ]);

        $active = $rows->where('status', 'active');

        return [
            'summary' => [
                'clients' => $active->count(),
                'suspended' => $rows->where('status', 'suspended')->count(),
                'units' => $active->sum('units'),
                // Ingreso mensual recurrente: lo que pagan al mes los clientes activos según su última foto, sin IVA.
                'mrr' => number_format($active->reduce(fn ($sum, $r) => bcadd($sum, $r['monthly'] ?? '0', 2), '0.00'), 2, '.', ''),
                'past_due' => $active->where('billing_status', 'past_due')->count(),
                'no_method' => $active->where('billing_status', 'no_method')->count(),
                'failed_charges' => SubscriptionCharge::whereIn('tenant_id', $ids)->where('status', 'failed')->count(),
                'pending_charges' => SubscriptionCharge::whereIn('tenant_id', $ids)->where('status', 'pending')->count(),
                'last_period' => $snapshots->max('period'),
            ],
            'clients' => $rows->values(),
        ];
    }

    public function find(string $id): DirectoryTenant
    {
        return $this->query()->whereKey($id)->firstOrFail();
    }

    /** Ficha de un cliente: datos, uso, cobros y facturas. */
    public function detail(DirectoryTenant $t): array
    {
        $local = Tenant::find($t->id);
        $usage = $local ? app(UsageMeter::class)->measure($local) : null; // solo si vive en esta celda
        $list = PriceList::version($t->price_list);

        return [
            ...$t->only('id', 'slug', 'name', 'status', 'cell_id', 'price_list', 'billing_cycle', 'billing_status', 'payment_method', 'billing_email'),
            'created_at' => $t->created_at?->toDateString(),
            'customer' => app(PlatformInvoicer::class)->customerData($t),
            'usage' => $usage,
            'quote' => $usage ? $list->quote($usage['units'], $t->billing_cycle ?? 'monthly')->toArray() : null,
            'charges' => SubscriptionCharge::where('tenant_id', $t->id)->orderByDesc('period')->limit(24)->get()
                ->map(fn (SubscriptionCharge $c) => [
                    ...$c->only('id', 'period', 'net', 'vat', 'total', 'status', 'invoice_number', 'platform_invoice_id', 'failure_message', 'invoice_error', 'attempts', 'hosted_invoice_url'),
                    'paid_at' => $c->paid_at?->toDateString(),
                ]),
            'snapshots' => UsageSnapshot::where('tenant_id', $t->id)->orderByDesc('period')->limit(12)
                ->get(['period', 'billable_units', 'properties', 'monthly_amount', 'price_list']),
            'booking_css' => $t->booking_css,
            // Páginas de reserva activas (solo si el cliente vive en esta celda).
            'booking_urls' => $local ? app(\App\Tenancy\TenantContext::class)->run($local, fn () => \App\Modules\Properties\Models\Property::where('booking_enabled', true)->orderBy('name')->get()
                ->map(fn ($p) => ['name' => $p->name, 'url' => $this->tenantUrl($t->slug, $p->bookingPath())])->all()) : [],
        ];
    }

    /** Guarda el CSS propio del motor de reservas del cliente. */
    public function setBookingCss(DirectoryTenant $t, ?string $css): void
    {
        $t->forceFill(['booking_css' => $css ?: null])->save();
        \Illuminate\Support\Facades\Cache::forget("booking-css:{$t->id}");
    }

    private function tenantUrl(string $slug, string $path): string
    {
        return \App\Http\Controllers\Web\CentralLoginController::tenantUrl(request(), $slug).$path;
    }

    /** Suspende o reactiva la cuenta: el directorio y su celda (deja de abrir y de facturarse). */
    public function setStatus(DirectoryTenant $t, string $status): void
    {
        if (! in_array($status, ['active', 'suspended'], true)) {
            throw new InvalidArgumentException("Estado no válido: {$status}");
        }
        $this->cells->setTenantStatus($t->cell, $t, $status);
        $t->forceFill(['status' => $status])->save();
        $this->router->forget($t->slug);
    }

    /** Cambia la tarifa del cliente (se aplica desde la próxima foto mensual). */
    public function changePlan(DirectoryTenant $t, string $priceList, string $cycle): void
    {
        PriceList::version($priceList); // existe
        $t->forceFill(['price_list' => $priceList, 'billing_cycle' => $cycle])->save();
    }

    /** Reintenta un cobro pendiente o fallido (factura y cobro, como el proceso mensual). */
    public function retry(SubscriptionCharge $charge): SubscriptionCharge
    {
        if (! in_array($charge->status, ['pending', 'failed'], true)) {
            throw new InvalidArgumentException(__('Este cobro no se puede reintentar.'));
        }

        return app(SubscriptionBilling::class)->charge($this->find($charge->tenant_id), $charge->period);
    }

    /**
     * Alta de un cliente con su usuario propietario. Devuelve la contraseña
     * inicial, que solo se enseña una vez.
     *
     * @return array{tenant: DirectoryTenant, password: string|null}
     */
    public function create(string $name, ?string $slug, string $ownerName, string $ownerEmail): array
    {
        $tenant = app(TenantProvisioner::class)->provision($name, $slug);

        $local = Tenant::find($tenant->id);
        if (! $local) {
            return ['tenant' => $tenant, 'password' => null]; // vive en otra celda: el usuario se crea allí
        }

        $password = Str::password(14, symbols: false);
        $this->context->run($local, fn () => User::create([
            'name' => $ownerName, 'email' => strtolower($ownerEmail), 'password' => $password,
            'role' => 'propietario', 'all_properties' => true,
        ]));

        return ['tenant' => $tenant, 'password' => $password];
    }
}
