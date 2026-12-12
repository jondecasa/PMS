<?php

namespace App\Console\Commands;

use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\Verifactu\Submitter;
use App\Modules\Properties\Models\LegalEntity;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Repaso de Verifactu en todos los clientes: envía a la AEAT los registros que
 * sigan pendientes (control de flujo, cortes de conexión, trabajos perdidos).
 */
class VerifactuSend extends Command
{
    protected $signature = 'verifactu:send';

    protected $description = 'Envía a la AEAT los registros de facturación Verifactu pendientes';

    public function handle(TenantContext $context, Submitter $submitter): int
    {
        $rows = [];
        $failed = false;
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            $context->run($tenant, function () use ($tenant, $submitter, &$rows, &$failed) {
                $ids = VerifactuRecord::where('status', 'pending')->distinct()->pluck('legal_entity_id');
                foreach (LegalEntity::whereIn('id', $ids)->get() as $entity) {
                    try {
                        $wait = $submitter->submit($entity);
                        $left = VerifactuRecord::where('legal_entity_id', $entity->id)->where('status', 'pending')->count();
                        $rows[] = [$tenant->slug, $entity->name, $left, $wait === null ? '—' : $wait.' s'];
                    } catch (\Throwable $e) {
                        report($e);
                        $failed = true;
                        $rows[] = [$tenant->slug, $entity->name, 'error', mb_substr($e->getMessage(), 0, 80)];
                    }
                }
            });
        }

        $rows ? $this->table(['Cliente', 'Sociedad', 'Pendientes', 'Siguiente envío'], $rows) : $this->info('Nada pendiente.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
