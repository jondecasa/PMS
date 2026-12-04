<?php

namespace App\Console\Commands;

use App\Modules\Customers\Customers;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Crea las fichas de cliente de las reservas que aún no tienen (las
 * anteriores a la ficha de cliente). Se puede repetir: solo toca las que
 * faltan. Las nuevas se enlazan solas al crearse.
 */
class CustomersLink extends Command
{
    protected $signature = 'customers:link';

    protected $description = 'Enlaza a su ficha de cliente las reservas que aún no la tienen';

    public function handle(TenantContext $context, Customers $customers): int
    {
        $total = 0;
        foreach (Tenant::all() as $tenant) {
            $total += $context->run($tenant, fn () => $customers->backfill());
        }
        $this->info("Reservas enlazadas: {$total}");

        return self::SUCCESS;
    }
}
