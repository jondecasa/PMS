<?php

namespace App\Console\Commands;

use App\Modules\Activity\Models\ActivityLog;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Borra del registro de actividad lo que tenga más de un año (cliente a cliente). */
class ActivityPrune extends Command
{
    public const DAYS = 365;

    protected $signature = 'activity:prune';

    protected $description = 'Borra las entradas del registro de actividad de hace más de un año';

    public function handle(TenantContext $context): int
    {
        $total = 0;
        foreach (Tenant::orderBy('slug')->get() as $tenant) {
            try {
                $total += $context->run($tenant, fn () => ActivityLog::where('created_at', '<', now()->subDays(self::DAYS))->delete());
            } catch (\Throwable $e) {
                report($e);
                $this->warn("Error en {$tenant->slug}");
            }
        }
        $this->info("Entradas borradas: {$total}");

        return self::SUCCESS;
    }
}
