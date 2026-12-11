<?php

namespace App\Modules\Ses\Jobs;

use App\Modules\Ses\BookingReport;
use App\Modules\Ses\Models\SesCommunication;
use App\Modules\Ses\SesClient;
use App\Modules\Ses\SesException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Envía a SES.Hospedajes el alta de una reserva (RH) o la anulación de una
 * comunicación, guarda el lote y deja a CheckSesCommunication la consulta
 * del resultado.
 */
class SendSesCommunication implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $communicationId) {}

    public function handle(BookingReport $report, SesClient $client): void
    {
        $c = SesCommunication::with('reservation.property.legalEntity', 'cancels')->find($this->communicationId);
        if (! $c || $c->status !== 'queued') {
            return; // descartada o ya enviada (idempotente ante reintentos)
        }
        $r = $c->reservation;
        $entity = $r->property->legalEntity;

        try {
            if ($c->operation === SesCommunication::ALTA) {
                if ($problems = $report->problems($r, requireCodes: ! SesClient::simulated())) {
                    $this->markFailed($c, implode(' ', $problems));

                    return;
                }
                $res = $client->submit($entity, $c->type, $report->xml($r));
            } else {
                if (! $c->cancels?->reference) {
                    $this->markFailed($c, __('La comunicación que se quiere anular no tiene código del Ministerio.'));

                    return;
                }
                $res = $client->annul($entity, [$c->cancels->reference]);
            }
        } catch (SesException $e) {
            if ($e->permanent) {
                $this->markFailed($c, $e->getMessage());

                return;
            }
            throw $e; // red o servicio caído: reintenta con espera
        }

        if ($res['code'] !== 0 || ! $res['lot']) {
            $this->markFailed($c, __('SES.Hospedajes rechaza el envío (:code): :text', ['code' => $res['code'], 'text' => $res['description']]));

            return;
        }

        $c->forceFill(['status' => 'submitted', 'lot' => $res['lot'], 'error' => null, 'submitted_at' => now()])->save();
        CheckSesCommunication::dispatch($c->id)->delay(now()->addSeconds((int) config('ses.check_delay', 60)));
    }

    public function failed(\Throwable $e): void
    {
        SesCommunication::whereKey($this->communicationId)->update([
            'status' => 'failed',
            'error' => mb_substr(__('No se ha podido enviar: :error', ['error' => $e->getMessage()]), 0, 1000),
        ]);
    }

    private function markFailed(SesCommunication $c, string $error): void
    {
        $c->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 1000)])->save();
    }
}
