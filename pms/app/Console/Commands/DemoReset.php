<?php

namespace App\Console\Commands;

use App\Modules\Demo\DemoScenario;
use App\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

/** Regenera las cuentas de demostración con las fechas de hoy (útil a diario o antes de una demo). */
class DemoReset extends Command
{
    protected $signature = 'demo:reset {slug? : cuenta demo concreta (por defecto, todas las de config/demo.php)}';

    protected $description = 'Borra la operativa de las cuentas demo y vuelve a crear sus reservas con las fechas de hoy';

    public function handle(DemoScenario $demo): int
    {
        if (! config('demo.enabled')) {
            $this->error('La regeneración de demos está desactivada (DEMO_RESET).');

            return self::FAILURE;
        }

        $slugs = $this->argument('slug') ? [$this->argument('slug')] : config('demo.tenants');
        foreach ($slugs as $slug) {
            $tenant = Tenant::where('slug', $slug)->first();
            if (! DemoScenario::allowed($tenant)) {
                $this->error("{$slug}: no existe o no es una cuenta demo.");

                return self::FAILURE;
            }
            $this->info("{$slug}: ".$demo->regenerate($tenant).' reservas creadas con fechas de hoy.');
        }

        return self::SUCCESS;
    }
}
