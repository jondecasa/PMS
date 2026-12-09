<?php

namespace App\Console\Commands;

use App\Modules\GuestEmails\GuestEmails;
use App\Modules\GuestEmails\Models\GuestEmailRule;
use App\Modules\Properties\Models\Property;
use App\Modules\WhatsApp\Models\WhatsAppTemplate;
use App\Modules\WhatsApp\WhatsApp;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Emails y WhatsApp automáticos al huésped (recordatorio, instrucciones de
 * llegada y reseña). Se programa cada hora: cada alojamiento envía los suyos a partir
 * de la hora que tiene configurada, en su zona horaria.
 */
class GuestEmailsSend extends Command
{
    protected $signature = 'guest-emails:send';

    protected $description = 'Envía los emails automáticos al huésped que tocan (recordatorio, llegada, reseña)';

    public function handle(TenantContext $context, GuestEmails $emails, WhatsApp $whatsapp): int
    {
        $rows = [];
        $failed = [];
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            try {
                $context->run($tenant, function () use ($tenant, $emails, $whatsapp, &$rows) {
                    $ids = GuestEmailRule::where('enabled', true)->where('kind', '!=', 'confirmation')->distinct()->pluck('property_id');
                    $waIds = WhatsAppTemplate::where('enabled', true)->where('kind', '!=', 'confirmation')->distinct()->pluck('property_id');
                    foreach (Property::whereIn('id', $ids->merge($waIds)->unique())->get() as $p) {
                        $n = $ids->contains($p->id) ? $emails->sendDue($p) : 0;
                        $w = $waIds->contains($p->id) ? $whatsapp->sendDue($p) : 0;
                        if ($n || $w) {
                            $rows[] = [$tenant->slug, $p->name, $n, $w];
                        }
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        $rows ? $this->table(['Cliente', 'Alojamiento', 'Emails', 'WhatsApp'], $rows) : $this->info('Ningún mensaje pendiente.');
        if ($failed) {
            $this->warn('Con errores: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
