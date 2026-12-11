<?php

namespace App\Modules\Billing;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Billing\Exceptions\SubscriptionBlocked;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Situación de pago de la suscripción de un cliente.
 *
 *  - ok:      al día (o sin cobros fallidos).
 *  - grace:   un cobro ha fallado; durante un mes desde el primer fallo todo
 *             funciona, con un aviso en todas las pantallas.
 *  - blocked: pasado ese mes, no se pueden crear reservas nuevas ni mover las
 *             existentes (fechas o unidad). El resto sigue funcionando: check-in,
 *             salidas, cobros, facturas… y las reservas que llegan de las OTA, que
 *             el huésped ya tiene confirmadas en el canal.
 *
 * Se levanta solo en cuanto se paga lo pendiente (billing_status vuelve a active).
 */
class BillingStanding
{
    public const GRACE_MONTHS = 1;

    public function __construct(private TenantContext $ctx) {}

    /** @return array{state: 'ok'|'grace'|'blocked', since: ?CarbonImmutable, blocks_at: ?CarbonImmutable} */
    public function for(?string $tenantId): array
    {
        $t = $tenantId ? DirectoryTenant::whereKey($tenantId)->first(['billing_status', 'past_due_since']) : null;
        if (! $t || $t->billing_status !== 'past_due') {
            return ['state' => 'ok', 'since' => null, 'blocks_at' => null];
        }
        $since = CarbonImmutable::parse($t->past_due_since ?? now());
        $blocksAt = $since->addMonthsNoOverflow(self::GRACE_MONTHS);

        return ['state' => now()->lt($blocksAt) ? 'grace' : 'blocked', 'since' => $since, 'blocks_at' => $blocksAt];
    }

    public function blocked(?string $tenantId = null): bool
    {
        return $this->for($tenantId ?? $this->ctx->id())['state'] === 'blocked';
    }

    /** Antes de crear una reserva o moverla (fechas o unidad). */
    public function ensureCanBook(): void
    {
        if ($this->blocked()) {
            throw new SubscriptionBlocked(__('La suscripción tiene un pago pendiente desde hace más de un mes: no se pueden crear reservas ni moverlas hasta que se pague.'));
        }
    }
}
