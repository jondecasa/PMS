<?php

namespace App\Console\Commands;

use App\Modules\Loyalty\Loyalty;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Pone a cada cliente en su nivel del club de fidelización. Cada noche. */
class LoyaltyRecalc extends Command
{
    protected $signature = 'loyalty:recalc';

    protected $description = 'Recalcula el nivel del club de fidelización de cada cliente';

    public function handle(TenantContext $context, Loyalty $loyalty): int
    {
        $rows = [];
        $failed = [];
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            try {
                $context->run($tenant, function () use ($tenant, $loyalty, &$rows) {
                    $n = $loyalty->recalc();
                    if ($n['up'] || $n['down']) {
                        $rows[] = [$tenant->slug, $n['up'], $n['down']];
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        $rows ? $this->table(['Cliente', 'Suben', 'Bajan'], $rows) : $this->info('Ningún cambio de nivel.');
        if ($failed) {
            $this->warn('Con errores: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
