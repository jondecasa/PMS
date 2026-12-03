<?php

namespace App\Modules\Invoicing\Jobs;

use App\Modules\Invoicing\Models\TicketBaiRecord;
use App\Modules\Invoicing\TicketBai\Sender;
use App\Modules\Properties\Models\LegalEntity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

/**
 * Remite a la hacienda foral los ficheros TicketBAI pendientes de una
 * sociedad, en orden, hasta el indicado.
 *
 * Modo "simulated": los da por recibidos con un código ficticio (la firma y el
 * encadenamiento son reales). Un fallo de red reintenta más tarde; un rechazo
 * queda anotado con el motivo.
 * Corre con el cliente que lo encoló (TenancyServiceProvider).
 */
class SendTicketBai implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    /** @var array<int, int> */
    public array $backoff = [60, 120, 300, 900, 1800, 3600];

    public function __construct(public string $recordId) {}

    public function handle(Sender $sender): void
    {
        $record = TicketBaiRecord::find($this->recordId);
        if (! $record || $record->status !== 'pending') {
            return;
        }

        $entity = LegalEntity::findOrFail($record->legal_entity_id);
        $pending = TicketBaiRecord::with('invoice')->where('legal_entity_id', $record->legal_entity_id)
            ->where('sequence', '<=', $record->sequence)->where('status', 'pending')
            ->orderBy('sequence')->get();

        foreach ($pending as $r) {
            $r->increment('attempts');
            try {
                $result = config('ticketbai.mode') === 'simulated'
                    ? ['status' => 'accepted', 'code' => 'SIM'.strtoupper(Str::random(13)), 'message' => 'Recibido (simulado: no se ha enviado a la hacienda foral).']
                    : $sender->send($r, $entity); // un fallo de red lanza excepción: la cola lo reintenta
            } catch (\App\Modules\Invoicing\InvoicingError $e) {
                // Falta de configuración (certificado, modelo no soportado): no sirve reintentar.
                $result = ['status' => 'rejected', 'code' => null, 'message' => $e->getMessage()];
            }

            $r->update(['status' => $result['status'], 'response_code' => $result['code'], 'response' => $result['message'], 'sent_at' => now()]);
        }
    }
}
