<?php

namespace App\Modules\Invoicing\Jobs;

use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\Verifactu\Submitter;
use App\Modules\Properties\Models\LegalEntity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Remite a la AEAT los registros pendientes de la sociedad del registro, en
 * orden de cadena y por lotes (Submitter). Si el control de flujo obliga a
 * esperar, vuelve a la cola para ese momento; además, verifactu:send repasa
 * cada minuto lo pendiente por si un trabajo se pierde.
 * Corre con el cliente que lo encoló (TenancyServiceProvider).
 */
class SendRecordToAeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    /** @var array<int, int> */
    public array $backoff = [60, 120, 300, 900, 1800, 3600];

    public function __construct(public string $recordId) {}

    public function handle(Submitter $submitter): void
    {
        $record = VerifactuRecord::find($this->recordId);
        if (! $record || $record->status !== 'pending') {
            return;
        }

        $wait = $submitter->submit(LegalEntity::findOrFail($record->legal_entity_id));
        if ($wait !== null && $this->job) {
            $this->release(max(1, $wait));
        }
    }
}
