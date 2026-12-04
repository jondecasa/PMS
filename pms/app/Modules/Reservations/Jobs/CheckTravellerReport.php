<?php

namespace App\Modules\Reservations\Jobs;

use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\SesClient;
use App\Modules\Ses\SesException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Consulta el lote de un parte enviado a SES.Hospedajes. El Ministerio los
 * procesa en diferido: mientras está pendiente o en proceso, vuelve a mirar.
 *
 *  - Aceptado: guarda el código de comunicación como acuse ("sent").
 *  - Rechazado: guarda el motivo ("failed") para corregir y reenviar.
 */
class CheckTravellerReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [120, 600];

    public function __construct(public string $reservationId, public int $attempt = 1) {}

    public function handle(SesClient $client): void
    {
        $r = Reservation::with('property.legalEntity')->findOrFail($this->reservationId);
        if ($r->ses_status !== 'submitted' || ! $r->ses_lot) {
            return;
        }

        try {
            $res = $client->lot($r->property->legalEntity, $r->ses_lot);
        } catch (SesException $e) {
            if ($e->permanent) {
                $this->markFailed($r, $e->getMessage());

                return;
            }
            throw $e;
        }

        if ($res['code'] !== 0) {
            $this->markFailed($r, __('SES.Hospedajes no deja consultar el envío (:code): :text', ['code' => $res['code'], 'text' => $res['description']]));

            return;
        }

        if (in_array($res['state'], [SesClient::LOT_PENDING, SesClient::LOT_PROCESSING, null], true)) {
            if ($this->attempt >= (int) config('ses.check_attempts', 10)) {
                // Se deja "submitted": el lote existe y se puede volver a consultar más tarde.
                $r->forceFill(['ses_error' => __('El Ministerio todavía no ha procesado el envío.')])->save();

                return;
            }
            self::dispatch($r->id, $this->attempt + 1)->delay(now()->addSeconds((int) config('ses.check_delay', 60) * $this->attempt));

            return;
        }

        $mine = collect($res['results'])->firstWhere('order', 1) ?? ($res['results'][0] ?? null);
        if (in_array($res['state'], [SesClient::LOT_OK, SesClient::LOT_PARTIAL], true) && $mine && $mine['code']) {
            $r->forceFill([
                'ses_status' => 'sent',
                'ses_reference' => $mine['code'],
                'ses_sent_at' => now(),
                'ses_error' => null,
            ])->save();

            return;
        }

        $this->markFailed($r, $mine['error'] ?? trim(($res['state_text'] ?? '') ?: __('Lote rechazado (estado :state).', ['state' => $res['state']])));
    }

    /**
     * Sin respuesta tras los reintentos (red o servicio caído): el lote sigue
     * existiendo, así que el parte se deja "submitted" con el aviso y lo vuelve
     * a consultar `ses:check` cada hora.
     */
    public function failed(\Throwable $e): void
    {
        Reservation::whereKey($this->reservationId)->where('ses_status', 'submitted')->update([
            'ses_error' => mb_substr(__('No se ha podido consultar el envío: :error', ['error' => $e->getMessage()]), 0, 1000),
        ]);
    }

    private function markFailed(Reservation $r, string $error): void
    {
        $r->forceFill(['ses_status' => 'failed', 'ses_error' => mb_substr($error, 0, 1000)])->save();
    }
}
