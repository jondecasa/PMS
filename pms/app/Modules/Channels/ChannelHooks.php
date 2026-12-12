<?php

namespace App\Modules\Channels;

use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Apunta para Channex los cambios que afectan a la disponibilidad o a los
 * precios, vengan de donde vengan (recepción, planning, configuración,
 * reservas importadas…). Solo hace algo si el alojamiento está conectado.
 */
class ChannelHooks
{
    public static function register(): void
    {
        $touch = fn (?string $property, string $kind, ?string $from = null, ?string $to = null) => app(ChannelManager::class)->touch($property, $kind, $from, $to);

        $reservation = function (Reservation $r) use ($touch) {
            if ($r->exists && ! $r->wasChanged(['arrival', 'departure', 'status', 'unit_id']) && ! $r->wasRecentlyCreated) {
                return;
            }
            if ($r->exists && $r->wasRecentlyCreated && $r->getChanges() && ! $r->wasChanged(['arrival', 'departure', 'status', 'unit_id'])) {
                return; // un segundo guardado de una recién creada que no toca fechas ni estado
            }
            $dates = array_filter([$r->arrival, $r->departure, $r->getOriginal('arrival'), $r->getOriginal('departure')]);
            $from = collect($dates)->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->min();
            $to = collect($dates)->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->max();
            $touch($r->property_id, 'availability', $from, CarbonImmutable::parse($to)->subDay()->toDateString());
        };
        Reservation::saved($reservation);
        Reservation::deleted($reservation);
        // Cambios hechos aquí sobre reservas de OTA que el canal no recibe: se apuntan para hacerlos allí.
        Reservation::saved(fn (Reservation $r) => app(BookingActions::class)->noteChange($r));

        $unit = function (Unit $u) use ($touch) {
            if (! $u->exists || $u->wasChanged(['maintenance', 'unit_type_id']) || ($u->wasRecentlyCreated && ! $u->getChanges())) {
                $touch($u->property_id, 'availability');
            }
        };
        Unit::saved($unit);
        Unit::deleted($unit);

        $rates = fn (Model $m) => $touch($m->property_id, 'rates');
        // Las tipologías son de la cuenta: afectan a todos los alojamientos donde haya unidades suyas.
        UnitType::saved(function (UnitType $t) use ($touch) {
            if ($t->wasChanged(['base_rate', 'capacity', 'included_guests', 'extra_adult', 'extra_child'])) {
                Unit::where('unit_type_id', $t->id)->distinct()->pluck('property_id')->each(fn ($p) => $touch($p, 'rates'));
            }
        });
        RatePlan::saved($rates);
        RatePlan::deleted($rates);
        Property::saved(function (Property $p) use ($touch) {
            if ($p->wasChanged('weekend_percent')) {
                $touch($p->id, 'rates');
            }
        });

        $season = function (RateSeason $s) use ($touch) {
            $dates = collect([$s->starts_on, $s->ends_on, $s->getOriginal('starts_on'), $s->getOriginal('ends_on')])
                ->filter()->map(fn ($d) => CarbonImmutable::parse($d)->toDateString());
            // Un cerrado a salidas afecta a la noche anterior: un día de margen.
            $touch($s->property_id, 'rates', CarbonImmutable::parse($dates->min())->subDay()->toDateString(), $dates->max());
        };
        RateSeason::saved($season);
        RateSeason::deleted($season);

        // Precios por temporada y tarifas de canal (los días pintados se apuntan desde el controlador).
        \App\Modules\Rates\Models\TariffPrice::saved($rates);
        \App\Modules\Rates\Models\TariffPrice::deleted($rates);
        \App\Modules\Rates\Models\ChannelTariff::saved($rates);
        \App\Modules\Rates\Models\ChannelTariff::deleted($rates);
        \App\Modules\Rates\Models\PriceSeason::deleted($rates);
    }
}
