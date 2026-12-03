<?php

namespace App\Console\Commands;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Billing\SubscriptionBilling;
use App\Modules\Billing\UsageSnapshot;
use Illuminate\Console\Command;

/**
 * Cobra la suscripción del mes a cada cliente con foto de uso.
 * Idempotente: repetirlo no cobra dos veces; reintenta los fallidos.
 * Programar el día 1 de cada mes para el mes anterior, tras billing:snapshot.
 */
class BillingCharge extends Command
{
    protected $signature = 'billing:charge {--period= : AAAA-MM (por defecto, el mes anterior)}';

    protected $description = 'Cobra con Stripe la suscripción del mes a partir de las fotos de uso';

    public function handle(SubscriptionBilling $billing): int
    {
        $period = $this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m');
        $this->line("Pasarela: {$billing->mode()} · periodo {$period}");

        $rows = [];
        $errors = 0;
        $tenantIds = UsageSnapshot::where('period', $period)->pluck('tenant_id');
        foreach (DirectoryTenant::whereIn('id', $tenantIds)->where('cell_id', config('cells.id'))->orderBy('slug')->get() as $t) {
            try {
                foreach ($billing->charge($t, $period) as $c) {
                    $rows[] = [$t->slug, $c->property_name ?? '—', number_format((float) $c->total, 2, ',', '.').' €', $c->status, $c->failure_message ?? ''];
                    $errors += $c->status === 'failed' ? 1 : 0;
                }
            } catch (\Throwable $e) {
                report($e);
                $rows[] = [$t->slug, '—', '—', 'error', $e->getMessage()];
                $errors++;
            }
        }

        $this->table(['Cliente', 'Alojamiento', 'Total (IVA incl.)', 'Estado', 'Detalle'], $rows);

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
