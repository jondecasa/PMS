<?php

namespace App\Modules\Reservations\Jobs;

use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\SesClient;
use App\Modules\Ses\SesException;
use App\Modules\Ses\TravellerReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Envía el parte de viajeros a SES.Hospedajes (RD 933/2021, plazo de 24 h).
 *
 * 1. Comprueba que estén todos los datos obligatorios; si falta alguno, la
 *    reserva queda "failed" con la lista, para completarla y reenviar.
 * 2. Da de alta la comunicación (PV) y guarda el número de lote.
 * 3. CheckTravellerReport consulta el lote hasta saber si el Ministerio la
 *    aceptó (código de comunicación) o la rechazó (motivo).
 *
 * Se ejecuta con el cliente que lo encoló (lo restaura TenancyServiceProvider).
 */
class SendTravellerReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $reservationId) {}

    public function handle(TravellerReport $report, SesClient $client): void
    {
        $r = Reservation::with('guests', 'property.legalEntity')->findOrFail($this->reservationId);

        if (in_array($r->ses_status, ['sent', 'submitted'], true)) {
            return; // idempotente ante reintentos
        }

        $problems = $report->problems($r, requireCodes: ! SesClient::simulated());
        if ($problems) {
            $this->markFailed($r, implode(' ', $problems));

            return;
        }

        try {
            $res = $client->submit($r->property->legalEntity, 'PV', $report->xml($r));
        } catch (SesException $e) {
            if ($e->permanent) {
                $this->markFailed($r, $e->getMessage());

                return;
            }
            throw $e; // red o servicio caído: reintenta con espera
        }

        if ($res['code'] !== 0 || ! $res['lot']) {
            $this->markFailed($r, __('SES.Hospedajes rechaza el envío (:code): :text', ['code' => $res['code'], 'text' => $res['description']]));

            return;
        }

        $r->forceFill([
            'ses_status' => 'submitted',
            'ses_lot' => $res['lot'],
            'ses_error' => null,
            'ses_submitted_at' => now(),
        ])->save();

        CheckTravellerReport::dispatch($r->id)->delay(now()->addSeconds((int) config('ses.check_delay', 60)));
    }

    public function failed(\Throwable $e): void
    {
        Reservation::whereKey($this->reservationId)->update([
            'ses_status' => 'failed',
            'ses_error' => mb_substr(__('No se ha podido enviar: :error', ['error' => $e->getMessage()]), 0, 1000),
        ]);
    }

    private function markFailed(Reservation $r, string $error): void
    {
        $r->forceFill(['ses_status' => 'failed', 'ses_error' => mb_substr($error, 0, 1000)])->save();
    }
}
