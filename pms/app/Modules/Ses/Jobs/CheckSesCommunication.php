<?php

namespace App\Modules\Ses\Jobs;

use App\Modules\Ses\BookingReports;
use App\Modules\Ses\Models\SesCommunication;
use App\Modules\Ses\SesClient;
use App\Modules\Ses\SesException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Consulta el lote de una comunicación de reserva enviada a SES.Hospedajes.
 *
 *  - Alta aceptada: guarda el código de comunicación. Si mientras tanto la
 *    reserva cambió o se canceló, la anula enseguida.
 *  - Anulación aceptada: el alta queda anulada.
 *  - Rechazo: guarda el motivo para corregir y reintentar.
 */
class CheckSesCommunication implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [120, 600];

    public function __construct(public string $communicationId, public int $attempt = 1) {}

    public function handle(SesClient $client, BookingReports $reports): void
    {
        $c = SesCommunication::with('reservation.property.legalEntity', 'cancels')->find($this->communicationId);
        if (! $c || $c->status !== 'submitted' || ! $c->lot) {
            return;
        }

        try {
            $res = $client->lot($c->reservation->property->legalEntity, $c->lot);
        } catch (SesException $e) {
            if ($e->permanent) {
                $this->markFailed($c, $e->getMessage());

                return;
            }
            throw $e;
        }

        if ($res['code'] !== 0) {
            $this->markFailed($c, __('SES.Hospedajes no deja consultar el envío (:code): :text', ['code' => $res['code'], 'text' => $res['description']]));

            return;
        }

        if (in_array($res['state'], [SesClient::LOT_PENDING, SesClient::LOT_PROCESSING, null], true)) {
            if ($this->attempt >= (int) config('ses.check_attempts', 10)) {
                $c->forceFill(['error' => __('El Ministerio todavía no ha procesado el envío.')])->save();

                return;
            }
            self::dispatch($c->id, $this->attempt + 1)->delay(now()->addSeconds((int) config('ses.check_delay', 60) * $this->attempt));

            return;
        }

        $mine = collect($res['results'])->firstWhere('order', 1) ?? ($res['results'][0] ?? null);
        $accepted = in_array($res['state'], [SesClient::LOT_OK, SesClient::LOT_PARTIAL], true) && ! ($mine['error'] ?? null);

        if ($c->operation === SesCommunication::ALTA && $accepted && ($mine['code'] ?? null)) {
            $c->forceFill(['status' => 'sent', 'reference' => $mine['code'], 'sent_at' => now(), 'error' => null])->save();
            if ($c->voided_at) {
                $reports->annul($c);
            }

            return;
        }
        if ($c->operation === SesCommunication::ANULACION && $accepted) {
            $c->forceFill(['status' => 'sent', 'sent_at' => now(), 'error' => null])->save();
            $c->cancels?->forceFill(['status' => 'cancelled'])->save();

            return;
        }

        $this->markFailed($c, $mine['error'] ?? trim(($res['state_text'] ?? '') ?: __('Lote rechazado (estado :state).', ['state' => $res['state']])));
    }

    /** Sin respuesta tras los reintentos: se deja "submitted" y la vuelve a consultar `ses:check`. */
    public function failed(\Throwable $e): void
    {
        SesCommunication::whereKey($this->communicationId)->where('status', 'submitted')->update([
            'error' => mb_substr(__('No se ha podido consultar el envío: :error', ['error' => $e->getMessage()]), 0, 1000),
        ]);
    }

    private function markFailed(SesCommunication $c, string $error): void
    {
        $c->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 1000)])->save();
    }
}
