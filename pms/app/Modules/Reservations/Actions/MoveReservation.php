<?php

namespace App\Modules\Reservations\Actions;

use App\Modules\Billing\BillingStanding;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Exceptions\UnitNotAvailable;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Rates\RateEngine;
use Illuminate\Support\Facades\DB;

/** Mover en el planning: cambiar fechas, noches o unidad. Recalcula el precio de las reservas directas. */
class MoveReservation
{
    public function __construct(private CreateReservation $create, private RateEngine $rates) {}

    /** @param  bool  $fromChannel  cambio que llega de la OTA (no se bloquea por impago) */
    public function handle(Reservation $reservation, string $unitId, string $arrival, string $departure, bool $fromChannel = false): Reservation
    {
        if (! $fromChannel) {
            app(BillingStanding::class)->ensureCanBook();
        }
        if (! in_array($reservation->status, Reservation::BLOCKING, true)) {
            throw new UnitNotAvailable(__('Solo se pueden mover reservas confirmadas o en casa.'));
        }
        if ($reservation->status === Reservation::CHECKED_IN && $arrival !== $reservation->arrival->toDateString()) {
            throw new UnitNotAvailable(__('La estancia ya empezó: solo se puede cambiar de unidad o la fecha de salida.'));
        }

        return $this->create->guardOverlap(fn () => DB::transaction(function () use ($reservation, $unitId, $arrival, $departure) {
            $unit = Unit::with('unitType')->lockForUpdate()->findOrFail($unitId);
            if ($unit->property_id !== $reservation->property_id) {
                // Otro alojamiento puede ser otra sociedad, con otras tarifas y otro registro en SES.
                throw new UnitNotAvailable(__('No se puede mover una reserva a otro alojamiento: cancélala y créala allí.'));
            }
            if ($unit->id !== $reservation->unit_id) {
                // Cambiar fechas en su misma unidad sí se permite: la reserva ya estaba allí.
                $this->create->assertBookable($unit);
            }
            $this->create->assertFree($unit, $arrival, $departure, $reservation->id);

            $reservation->fill([
                'unit_id' => $unit->id,
                'property_id' => $unit->property_id,
                'arrival' => $arrival,
                'departure' => $departure,
            ]);
            if (in_array($reservation->channel, Reservation::OWN_CHANNELS, true)) {
                // Mismo plan y mismas personas, con los precios de las nuevas fechas o unidad.
                $plan = $reservation->rate_plan_id ? \App\Modules\Rates\Models\RatePlan::find($reservation->rate_plan_id) : null;
                $quote = $this->rates->quote($unit, $arrival, $departure, $reservation->adults, $reservation->children ?? 0, $plan, $reservation->channel);
                $reservation->total = $quote['total'];
                $reservation->nightly = $quote['nights'];
            }
            $reservation->save();

            // La disponibilidad nueva se envía a Channex sola (ChannelHooks). Al canal no se le
            // cambia la reserva: un cambio de fechas de una OTA lo pide el huésped en la OTA.
            return $reservation->refresh();
        }));
    }
}
