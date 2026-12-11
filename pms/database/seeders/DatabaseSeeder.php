<?php

namespace Database\Seeders;

use App\Directory\Models\Cell;
use App\Models\User;
use App\Modules\Demo\DemoSpaces;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Datos de demostración: una celda local y los espacios demo de DemoSpaces
 * (apartamentos y casa rural, hotel y hostal).
 *
 * Contraseña de todos los usuarios de demo: password
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $cell = Cell::updateOrCreate(['id' => config('cells.id')], [
            'name' => 'Celda local',
            'region' => 'local',
            'base_url' => config('app.url'),
            'status' => Cell::OPEN,
            'capacity' => config('cells.default_capacity'),
        ]);

        // Empresa del PMS que emite las facturas de suscripción (datos PROVISIONALES:
        // en un entorno real, php artisan platform:setup "Razón social" NIF).
        \Illuminate\Support\Facades\Artisan::call('platform:setup', ['name' => 'PENDIENTE - Kaku SL', 'tax_id' => 'B00000000', '--city' => 'Madrid']);
        $platform = Tenant::where('slug', config('billing.issuer.tenant'))->first();
        app(TenantContext::class)->run($platform, fn () => User::where('email', 'admin@'.config('billing.issuer.tenant').'.test')->update(['password' => bcrypt('password')]));
        $this->command?->info('Empresa de Kaku: admin@'.config('billing.issuer.tenant').'.test / password');

        foreach (DemoSpaces::spaces() as $slug => $spec) {
            app(DemoSpaces::class)->ensure($slug, $cell->id);
            foreach ($spec['users'] as [, $email]) {
                $this->command?->info("{$spec['name']}: {$email} / password");
            }
        }
    }
}
