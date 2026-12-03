<?php

namespace App\Console\Commands;

use App\Modules\Billing\UsageMeter;
use App\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Foto mensual de uso de los clientes de esta celda. Programar el día 1 de
 * cada mes para el mes anterior (o a diario para el mes en curso).
 */
class BillingSnapshot extends Command
{
    protected $signature = 'billing:snapshot {--period= : AAAA-MM (por defecto, el mes actual)}';

    protected $description = 'Mide las unidades facturables de cada alojamiento y guarda el importe de su suscripción';

    public function handle(UsageMeter $meter): int
    {
        $period = $this->option('period') ?: now()->format('Y-m');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $this->error('Periodo no válido: usa AAAA-MM.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = [];
        // La empresa del PMS (emisora de las facturas) no se cobra a sí misma.
        foreach (Tenant::where('status', Tenant::ACTIVE)->where('slug', '!=', config('billing.issuer.tenant'))->orderBy('slug')->get() as $tenant) {
            // Un cliente con problemas no debe impedir medir a los demás.
            try {
                foreach ($meter->snapshot($tenant, $period) as $s) {
                    $rows[] = [$tenant->slug, $s->property_name, $s->billable_units, $s->price_list, number_format((float) $s->monthly_amount, 2, ',', '.').' €'];
                }
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        $this->table(['Cliente', 'Alojamiento', 'Unidades', 'Tarifa', 'Mensual (sin IVA)'], $rows);
        $this->info("Uso de {$period} guardado en el directorio.");
        if ($failed) {
            $this->warn('Sin medir (revisar su registro en el directorio): '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
