<?php

namespace App\Modules\Reservations\Jobs;

use App\Modules\Reservations\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

/**
 * Envía el parte de viajeros a SES.Hospedajes (RD 933/2021, plazo de 24 h).
 *
 * SIMULADO: genera una referencia de acuse. La integración real usará el
 * servicio web del Ministerio del Interior con las credenciales del alojamiento.
 * Se ejecuta con el cliente que lo encoló (lo restaura TenancyServiceProvider).
 */
class SendTravellerReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public string $reservationId) {}

    public function handle(): void
    {
        $reservation = Reservation::with('guests')->findOrFail($this->reservationId);

        if ($reservation->ses_status === 'sent') {
            return; // idempotente ante reintentos
        }

        $reservation->forceFill([
            'ses_status' => 'sent',
            'ses_reference' => 'SES-'.strtoupper(Str::random(8)),
            'ses_sent_at' => now(),
        ])->save();
    }

    public function failed(\Throwable $e): void
    {
        Reservation::whereKey($this->reservationId)->update(['ses_status' => 'failed']);
    }
}
