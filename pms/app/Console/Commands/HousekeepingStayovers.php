<?php

namespace App\Console\Commands;

use App\Modules\Housekeeping\Housekeeping;
use App\Modules\Properties\Models\Property;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Revisión nocturna de habitaciones ocupadas. Se programa cada hora: en cada
 * alojamiento que la tiene activada actúa cuando son las 4 en SU zona
 * horaria (Canarias va una hora por detrás), una sola vez por día.
 */
class HousekeepingStayovers extends Command
{
    /** Hora local a la que se pasan las habitaciones ocupadas a «Por revisar». */
    public const HOUR = 4;

    protected $signature = 'housekeeping:stayovers {--now : Ejecutar ya en todos los alojamientos activados, sin esperar a las 4}';

    protected $description = 'Pasa a «Por revisar» las unidades limpias con huésped que no sale hoy (alojamientos con la opción activada)';

    public function handle(TenantContext $context, Housekeeping $housekeeping): int
    {
        $rows = [];
        $failed = [];
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            // Un cliente con problemas no debe impedir la pasada de los demás.
            try {
                $context->run($tenant, function () use ($tenant, $housekeeping, &$rows) {
                    foreach (Property::where('auto_inspect_stayovers', true)->get() as $p) {
                        $local = CarbonImmutable::now($p->timezone ?: config('app.timezone'));
                        $today = $local->toDateString();
                        if (! $this->option('now') && $local->hour !== self::HOUR) {
                            continue;
                        }
                        if ($p->auto_inspect_last_run?->toDateString() === $today) {
                            continue; // ya se hizo hoy
                        }
                        $n = $housekeeping->inspectStayovers($p, $today);
                        $p->forceFill(['auto_inspect_last_run' => $today])->save();
                        $rows[] = [$tenant->slug, $p->name, $today, $n];
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        if ($rows) {
            $this->table(['Cliente', 'Alojamiento', 'Día', 'Unidades a «Por revisar»'], $rows);
        } else {
            $this->info('Ningún alojamiento pendiente a esta hora.');
        }
        if ($failed) {
            $this->warn('Con errores: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
