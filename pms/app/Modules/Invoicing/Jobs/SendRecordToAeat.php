<?php

namespace App\Modules\Invoicing\Jobs;

use App\Modules\Invoicing\Models\VerifactuRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Remite a la AEAT los registros pendientes de una sociedad, en orden de
 * cadena, hasta el indicado (la AEAT exige recibirlos en orden).
 *
 * Modo "simulated": los acepta con un CSV ficticio. El envío real (SOAP con
 * el certificado electrónico de la sociedad) está pendiente.
 * Corre con el cliente que lo encoló (TenancyServiceProvider).
 */
class SendRecordToAeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    /** @var array<int, int> */
    public array $backoff = [60, 120, 300, 900, 1800, 3600];

    public function __construct(public string $recordId) {}

    public function handle(): void
    {
        $record = VerifactuRecord::find($this->recordId);
        if (! $record || $record->status === 'accepted') {
            return;
        }

        $pending = VerifactuRecord::where('legal_entity_id', $record->legal_entity_id)
            ->where('sequence', '<=', $record->sequence)
            ->whereIn('status', ['pending', 'rejected'])
            ->orderBy('sequence')
            ->get();

        foreach ($pending as $r) {
            $r->increment('attempts');
            match (config('verifactu.mode')) {
                'simulated' => $r->update([
                    'status' => 'accepted',
                    'aeat_csv' => 'SIM'.strtoupper(Str::random(13)),
                    'aeat_response' => 'Aceptado (simulado: no se ha enviado a la AEAT).',
                    'sent_at' => now(),
                ]),
                default => throw new RuntimeException('Envío real a la AEAT pendiente de implementar (modo '.config('verifactu.mode').').'),
            };
        }
    }
}
