<?php

namespace App\Console\Commands;

use App\Modules\Reservations\Jobs\CheckTravellerReport;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Vuelve a consultar los partes enviados a SES.Hospedajes que siguen sin
 * respuesta (el Ministerio tardó más de lo previsto o la consulta falló).
 * Una consulta por parte y ejecución; los recién enviados los sigue
 * consultando su propio job.
 */
class SesCheck extends Command
{
    protected $signature = 'ses:check';

    protected $description = 'Consulta en SES.Hospedajes los partes enviados que siguen sin respuesta';

    public function handle(TenantContext $context): int
    {
        $total = 0;
        $last = (int) config('ses.check_attempts', 10);
        foreach (Tenant::where('status', Tenant::ACTIVE)->get() as $tenant) {
            try {
                $total += $context->run($tenant, function () use ($last) {
                    $ids = Reservation::where('ses_status', 'submitted')->whereNotNull('ses_lot')
                        ->where('ses_submitted_at', '<', now()->subHour())->pluck('id');
                    // Con el último intento: si sigue pendiente, no encadena más consultas.
                    $ids->each(fn ($id) => CheckTravellerReport::dispatch($id, $last));

                    return $ids->count();
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->info($total ? "Partes consultados: {$total}" : 'Ningún parte pendiente de respuesta.');

        return self::SUCCESS;
    }
}
