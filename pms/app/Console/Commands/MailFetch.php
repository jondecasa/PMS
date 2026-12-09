<?php

namespace App\Console\Commands;

use App\Modules\Mail\Inbox\Inbox;
use App\Modules\Mail\Models\MailAccount;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Lee el buzón (IMAP) de cada alojamiento con la lectura activada: guarda los
 * emails nuevos, los enlaza a su reserva y avisa al equipo. Cada 5 minutos.
 */
class MailFetch extends Command
{
    protected $signature = 'mail:fetch';

    protected $description = 'Descarga los emails nuevos de los buzones de los alojamientos';

    public function handle(TenantContext $context, Inbox $inbox): int
    {
        $rows = [];
        $failed = [];
        foreach (Tenant::where('status', Tenant::ACTIVE)->orderBy('slug')->get() as $tenant) {
            try {
                $context->run($tenant, function () use ($tenant, $inbox, &$rows) {
                    foreach (MailAccount::where('imap_enabled', true)->get() as $account) {
                        $n = $inbox->sync($account);
                        if ($n || $account->imap_error) {
                            $rows[] = [$tenant->slug, $account->email, $n, $account->imap_error ?? ''];
                        }
                    }
                });
            } catch (\Throwable $e) {
                report($e);
                $failed[] = $tenant->slug;
            }
        }

        $rows ? $this->table(['Cliente', 'Buzón', 'Nuevos', 'Error'], $rows) : $this->info('Ningún email nuevo.');
        if ($failed) {
            $this->warn('Con errores: '.implode(', ', $failed));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
