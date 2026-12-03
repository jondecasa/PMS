<?php

namespace App\Console\Commands;

use App\Modules\Channels\BookingImporter;
use App\Modules\Channels\ChannelManager;
use App\Modules\Channels\Models\ChannelConnection;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Pasada de Channex en todos los clientes: envía la disponibilidad y los
 * precios que han cambiado y recoge las reservas pendientes.
 */
class ChannexSync extends Command
{
    protected $signature = 'channex:sync {--all : Enviar todo el horizonte, no solo lo cambiado}';

    protected $description = 'Envía a Channex la disponibilidad y los precios cambiados y recoge las reservas nuevas';

    public function handle(TenantContext $context, ChannelManager $manager, BookingImporter $importer): int
    {
        $rows = [];
        $failed = [];
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            try {
                $context->run($tenant, function () use ($tenant, $manager, $importer, &$rows) {
                    foreach (ChannelConnection::with('property')->where('active', true)->get() as $conn) {
                        if ($this->option('all')) {
                            $manager->touchAll($conn->property_id);
                        }
                        $sent = $manager->pushPending($conn);
                        $in = $importer->pull($conn);
                        $rows[] = [$tenant->slug, $conn->property->name, $sent, $in['ok'], $in['failed']];
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        if ($rows) {
            $this->table(['Cliente', 'Alojamiento', 'Envíos', 'Reservas', 'Con error'], $rows);
        } else {
            $this->info('Ningún alojamiento conectado a Channex.');
        }
        if ($failed) {
            $this->warn('Con errores: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
