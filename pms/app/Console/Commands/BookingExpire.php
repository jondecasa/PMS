<?php

namespace App\Console\Commands;

use App\Modules\BookingEngine\BookingEngine;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Cancela las reservas web no pagadas a tiempo y libera sus unidades. */
class BookingExpire extends Command
{
    protected $signature = 'booking:expire';

    protected $description = 'Cancela las reservas del motor web que no se pagaron a tiempo';

    public function handle(TenantContext $context, BookingEngine $engine): int
    {
        $total = 0;
        foreach (Tenant::where('status', Tenant::ACTIVE)->get() as $tenant) {
            try {
                $total += $context->run($tenant, fn () => $engine->expire());
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->info($total ? "Reservas canceladas por falta de pago: {$total}" : 'Ninguna reserva caducada.');

        return self::SUCCESS;
    }
}
