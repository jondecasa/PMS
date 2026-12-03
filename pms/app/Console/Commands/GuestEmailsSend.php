<?php

namespace App\Console\Commands;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\Properties\Models\Property;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Emails automáticos al huésped (recordatorio, instrucciones de llegada y
 * reseña). Se programa cada hora: cada alojamiento envía los suyos a partir
 * de la hora que tiene configurada, en su zona horaria.
 */
class GuestEmailsSend extends Command
{
    protected $signature = 'guest-emails:send';

    protected $description = 'Envía los emails automáticos al huésped que tocan (recordatorio, llegada, reseña)';

    public function handle(TenantContext $context, GuestEmails $emails): int
    {
        $rows = [];
        $failed = [];
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            try {
                $context->run($tenant, function () use ($tenant, $emails, &$rows) {
                    $ids = GuestEmailRule::where('enabled', true)->where('kind', '!=', 'confirmation')->distinct()->pluck('property_id');
                    foreach (Property::whereIn('id', $ids)->get() as $p) {
                        if ($n = $emails->sendDue($p)) {
                            $rows[] = [$tenant->slug, $p->name, $n];
                        }
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        $rows ? $this->table(['Cliente', 'Alojamiento', 'Emails'], $rows) : $this->info('Ningún email pendiente.');
        if ($failed) {
            $this->warn('Con errores: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
