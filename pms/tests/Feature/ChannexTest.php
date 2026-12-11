<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Channels\BookingImporter;
use App\Modules\Channels\ChannelManager;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Channex\SimulatedChannex;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\ChannelEvent;
use App\Modules\Channels\Models\ChannelMapping;
use App\Modules\Channels\Models\ChannelPending;
use App\Modules\Rates\Models\ChannelTariff;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Channel manager (Channex, en modo simulado): conexión, envío de ARI y reservas que entran. */
class ChannexTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-01 10:00:00'); // lunes
        config(['services.channex.api_key' => null, 'services.channex.horizon' => 60]);
        $this->a = $this->makeTenantWithData('a'); // Doble (2 pax, 100 €), A1 y A2; reserva en A1 del 1 al 4 de marzo
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function sim(): SimulatedChannex
    {
        return app(ChannexApi::class);
    }

    private function connect(): ChannelConnection
    {
        return $this->in(function () {
            $conn = app(ChannelManager::class)->connect($this->a['property']);
            app(ChannelManager::class)->pushPending($conn);

            return $conn;
        });
    }

    /** Valor que tiene una fecha en una lista de rangos enviada a Channex. */
    private function at(array $values, string $date, string $key, ?string $id = null): mixed
    {
        foreach ($values as $v) {
            if ($v['date_from'] <= $date && $date <= $v['date_to'] && (! $id || ($v['room_type_id'] ?? $v['rate_plan_id']) === $id)) {
                return $v[$key];
            }
        }

        return null;
    }

    private function room(ChannelConnection $c): string
    {
        return $this->in(fn () => ChannelMapping::where('property_id', $c->property_id)->where('kind', 'room')->value('channex_id'));
    }

    private function revision(ChannelConnection $c, array $over = [], array $room = []): array
    {
        return array_replace([
            'booking_id' => 'bk-1', 'status' => 'new', 'ota' => 'Booking.com', 'ota_code' => '4455667788',
            'arrival' => '2027-02-10', 'departure' => '2027-02-13', 'amount' => '345.50', 'currency' => 'EUR',
            'notes' => 'Llegada tarde', 'payment_collect' => 'property',
            'customer' => ['name' => 'Emma Schmidt', 'email' => 'emma@example.com', 'phone' => '+49 151 000'],
            'rooms' => [array_replace(['room_type_id' => $this->room($c), 'rate_plan_id' => null, 'arrival' => $over['arrival'] ?? '2027-02-10', 'departure' => $over['departure'] ?? '2027-02-13', 'adults' => 2, 'children' => 0, 'amount' => '345.50'], $room)],
        ], $over);
    }

    private function pull(ChannelConnection $c): array
    {
        return $this->in(fn () => app(BookingImporter::class)->pull($c->fresh()));
    }

    public function test_conectar_crea_la_estructura_y_envia_disponibilidad_y_precios(): void
    {
        $c = $this->connect();

        $this->assertStringStartsWith('sim-', $c->channex_property_id);
        $this->assertSame($this->a['tenant']->id, DB::connection('directory')->table('channex_properties')->where('channex_property_id', $c->channex_property_id)->value('tenant_id'));
        $this->in(function () {
            $this->assertSame(1, ChannelMapping::where('kind', 'room')->count());
            $this->assertSame(1, ChannelMapping::where('kind', 'rate')->whereNull('rate_plan_id')->count()); // sin planes: uno con el precio de la noche
            $this->assertSame(0, ChannelPending::count());
        });

        $avail = $this->sim()->last($c->channex_property_id, 'availability');
        $this->assertSame(2, $this->at($avail, '2027-02-01', 'availability'));
        $this->assertSame(1, $this->at($avail, '2027-03-01', 'availability')); // A1 ocupada del 1 al 4
        $this->assertSame(1, $this->at($avail, '2027-03-03', 'availability'));
        $this->assertSame(2, $this->at($avail, '2027-03-04', 'availability'));
        $this->assertNull($this->at($avail, '2027-04-05', 'availability')); // fuera del horizonte (60 días)
        $this->assertCount(3, $avail); // días seguidos iguales: un solo rango

        $rates = $this->sim()->last($c->channex_property_id, 'restrictions');
        $this->assertSame('100.00', $this->at($rates, '2027-02-04', 'rate')); // jueves
        $this->assertSame('120.00', $this->at($rates, '2027-02-05', 'rate')); // viernes
        $this->assertSame(1, $this->at($rates, '2027-02-05', 'min_stay_arrival'));
        $this->in(fn () => $this->assertSame(2, ChannelEvent::where('status', 'ok')->whereIn('kind', ['availability', 'rates'])->count()));
    }

    public function test_los_cambios_se_apuntan_y_se_envian_juntos_solo_si_esta_conectado(): void
    {
        $new = fn ($unit, $from, $to) => $this->in(fn () => app(CreateReservation::class)->handle(['unit_id' => $this->a['units'][$unit]->id, 'arrival' => $from, 'departure' => $to, 'holder_name' => 'X']));

        $new(1, '2027-02-10', '2027-02-12');
        $this->in(fn () => $this->assertSame(0, ChannelPending::count())); // sin conexión no se apunta nada

        // Temporada pintada a 180 antes de conectar (no se apunta nada).
        $types = collect($this->a['units'])->pluck('unit_type_id')->unique()->mapWithKeys(fn ($t) => [$t => 180])->all();
        $this->paintSeason($this->a['tenant'], $this->a['property']->id, 'Carnaval', '2027-02-12', '2027-02-14', $types);

        $c = $this->connect();
        $new(1, '2027-02-20', '2027-02-22');
        $this->in(function () {
            $p = ChannelPending::sole();
            $this->assertSame(['availability', '2027-02-20', '2027-02-21'], [$p->kind, $p->date_from->toDateString(), $p->date_to->toDateString()]);
        });

        // Una temporada con restricciones cambia precios y restricciones de sus fechas.
        $this->in(fn () => RateSeason::create(['property_id' => $this->a['property']->id, 'name' => 'Carnaval', 'starts_on' => '2027-02-12', 'ends_on' => '2027-02-14', 'min_stay' => 2, 'closed_to_arrival' => true]));
        $this->in(fn () => $this->assertSame(2, app(ChannelManager::class)->pushPending($c->fresh())));
        $this->in(fn () => $this->assertSame(0, ChannelPending::count()));

        $avail = $this->sim()->last($c->channex_property_id, 'availability');
        $this->assertSame(1, $this->at($avail, '2027-02-20', 'availability')); // A2 ocupada, A1 libre
        $this->assertSame('2027-02-20', $avail[0]['date_from']); // solo el rango cambiado
        $rates = $this->sim()->last($c->channex_property_id, 'restrictions');
        $this->assertSame('216.00', $this->at($rates, '2027-02-12', 'rate')); // viernes: 180 + 20 %
        $this->assertSame(2, $this->at($rates, '2027-02-13', 'min_stay_arrival'));
        $this->assertTrue($this->at($rates, '2027-02-14', 'closed_to_arrival'));
        $this->assertFalse($this->at($rates, '2027-02-11', 'closed_to_arrival'));
        $this->assertNull($this->at($rates, '2027-02-15', 'rate')); // fuera del rango cambiado: no se reenvía
    }

    public function test_una_reserva_de_booking_entra_en_una_unidad_libre_y_se_confirma(): void
    {
        $c = $this->connect();
        $this->sim()->enqueue($c->channex_property_id, $this->revision($c));

        $this->assertSame(['ok' => 1, 'failed' => 0], $this->pull($c));
        $this->assertSame([], $this->sim()->bookingFeed($c->channex_property_id)); // ack

        $r = $this->in(fn () => Reservation::with('unit')->where('channel_booking_id', 'bk-1:0')->sole());
        $this->assertSame(['booking', '4455667788', 'Emma Schmidt', '345.50', 'A1', 'confirmed'], [$r->channel, $r->channel_ref, $r->holder_name, $r->total, $r->unit->name, $r->status]);
        $this->assertSame('2027-02-10', $r->arrival->toDateString());
        $this->assertStringContainsString('Llegada tarde', $r->notes);

        // Y su disponibilidad queda apuntada para enviarse.
        $this->in(fn () => $this->assertSame(1, ChannelPending::where('kind', 'availability')->count()));
        $this->in(fn () => $this->assertSame('ok', ChannelEvent::where('ref', '!=', null)->sole()->status));

        // Repetir la descarga no duplica nada.
        $this->assertSame(['ok' => 0, 'failed' => 0], $this->pull($c));
    }

    public function test_sin_unidad_libre_queda_como_error_y_entra_sola_al_liberarse(): void
    {
        $c = $this->connect();
        $this->sim()->enqueue($c->channex_property_id, $this->revision($c, ['booking_id' => 'bk-9', 'arrival' => '2027-03-02', 'departure' => '2027-03-03']));
        $other = $this->in(fn () => app(CreateReservation::class)->handle(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-05', 'holder_name' => 'Ocupa A2']));

        $this->assertSame(['ok' => 0, 'failed' => 1], $this->pull($c));
        $this->assertSame(['ok' => 0, 'failed' => 1], $this->pull($c));
        $event = $this->in(fn () => ChannelEvent::whereNotNull('ref')->sole());
        $this->assertSame(['error', 2], [$event->status, $event->attempts]);
        $this->assertStringContainsString('Overbooking', $event->message);
        $this->assertCount(1, $this->sim()->bookingFeed($c->channex_property_id)); // no se confirmó

        $this->in(fn () => $other->forceFill(['status' => Reservation::CANCELLED])->save());
        $this->assertSame(['ok' => 1, 'failed' => 0], $this->pull($c));
        $this->in(fn () => $this->assertSame('ok', ChannelEvent::whereNotNull('ref')->sole()->status));
        $this->in(fn () => $this->assertSame('A2', Reservation::with('unit')->where('channel_booking_id', 'bk-9:0')->sole()->unit->name));
    }

    public function test_modificacion_y_cancelacion_desde_el_canal(): void
    {
        $c = $this->connect();
        $this->sim()->enqueue($c->channex_property_id, $this->revision($c));
        $this->pull($c);

        // Cambia fechas a unas en las que A1 está ocupada (1-4 marzo): pasa a A2.
        $this->sim()->enqueue($c->channex_property_id, $this->revision($c, ['status' => 'modified', 'arrival' => '2027-03-02', 'departure' => '2027-03-05', 'amount' => '400.00'], ['amount' => '400.00']));
        $this->assertSame(['ok' => 1, 'failed' => 0], $this->pull($c));
        $r = $this->in(fn () => Reservation::with('unit')->where('channel_booking_id', 'bk-1:0')->sole());
        $this->assertSame(['2027-03-02', '2027-03-05', 'A2', '400.00'], [$r->arrival->toDateString(), $r->departure->toDateString(), $r->unit->name, $r->total]);

        $this->sim()->enqueue($c->channex_property_id, $this->revision($c, ['status' => 'cancelled']));
        $this->assertSame(['ok' => 1, 'failed' => 0], $this->pull($c));
        $this->assertSame('cancelled', $this->in(fn () => $r->fresh()->status));
        $this->in(fn () => $this->assertSame(1, Reservation::where('channel_booking_id', 'like', 'bk-1:%')->count()));
    }

    public function test_un_plan_borrado_cierra_la_venta_de_su_tarifa(): void
    {
        $plan = $this->in(fn () => RatePlan::create(['property_id' => $this->a['property']->id, 'name' => 'No reembolsable', 'percent' => -10, 'is_default' => true]));
        $c = $this->connect();
        $rateId = $this->in(fn () => ChannelMapping::where('rate_plan_id', $plan->id)->value('channex_id'));
        $this->assertSame('90.00', $this->at($this->sim()->last($c->channex_property_id, 'restrictions'), '2027-02-04', 'rate', $rateId));

        $this->in(fn () => $plan->delete());
        $this->in(fn () => app(ChannelManager::class)->pushPending($c->fresh()));
        $this->assertTrue($this->at($this->sim()->last($c->channex_property_id, 'restrictions'), '2027-02-04', 'stop_sell', $rateId));
    }

    public function test_webhook_protegido_y_enrutado_al_cliente(): void
    {
        $c = $this->connect();
        $this->sim()->enqueue($c->channex_property_id, $this->revision($c));
        $send = fn (?string $secret, string $property) => $this->postJson('/directory/webhooks/channex', ['event' => 'booking', 'property_id' => $property], array_filter(['X-Channex-Secret' => $secret]));

        $send('x', $c->channex_property_id)->assertStatus(503); // sin configurar
        config(['services.channex.webhook_secret' => 'secreto']);
        $send('otro', $c->channex_property_id)->assertStatus(401);
        $send('secreto', 'desconocida')->assertOk()->assertJsonPath('ignored', 'propiedad desconocida');
        $send('secreto', $c->channex_property_id)->assertOk()->assertJsonPath('ok', 1);
        $this->in(fn () => $this->assertSame(1, Reservation::where('channel', 'booking')->whereNotNull('channel_booking_id')->count()));
    }

    public function test_pantalla_de_canales_conectar_simular_y_aislamiento(): void
    {
        $b = $this->makeTenantWithData('b');
        $url = fn (string $path, string $slug = 'a') => "http://{$slug}.pms.test{$path}";
        $pid = $this->a['property']->id;

        $this->actingAs($this->a['user'])->post($url("/configuracion/canales/{$pid}"))->assertRedirect()->assertSessionHas('success');
        $this->actingAs($this->a['user'])->post($url("/configuracion/canales/{$pid}/simular"), ['action' => 'new', 'ota' => 'Airbnb'])->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(1, Reservation::where('channel', 'airbnb')->whereNotNull('channel_booking_id')->count()));
        $this->actingAs($this->a['user'])->post($url("/configuracion/canales/{$pid}/simular"), ['action' => 'cancel'])->assertSessionHas('success');
        $this->in(fn () => $this->assertSame('cancelled', Reservation::where('channel', 'airbnb')->whereNotNull('channel_booking_id')->sole()->status));

        $this->actingAs($this->a['user'])->get($url('/configuracion'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('channels.simulated', true)->where('channels.properties.0.connection.active', true)->has('channels.properties.0.events', 7)); // conexión, 2 envíos, alta, envío, cancelación, envío

        // Pausa: no se apunta nada.
        $this->actingAs($this->a['user'])->put($url("/configuracion/canales/{$pid}/activa"), ['active' => false])->assertSessionHas('success');
        $this->in(fn () => ChannelPending::query()->delete());
        $this->in(fn () => app(CreateReservation::class)->handle(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-10', 'departure' => '2027-02-11', 'holder_name' => 'X']));
        $this->in(fn () => $this->assertSame(0, ChannelPending::count()));

        // Otro cliente no ve ni toca este alojamiento.
        $this->actingAs($b['user'])->post($url("/configuracion/canales/{$pid}", 'b'))->assertNotFound();

        $this->actingAs($this->a['user'])->delete($url("/configuracion/canales/{$pid}"))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(0, ChannelConnection::count() + ChannelMapping::count()));
        $this->assertSame(0, DB::connection('directory')->table('channex_properties')->count());
    }

    public function test_cada_ota_con_tarifa_propia_tiene_su_rate_plan_con_sus_precios(): void
    {
        // Booking.com a +15 % sobre la base; el motor de reservas no pasa por Channex.
        $this->in(function () {
            ChannelTariff::create(['property_id' => $this->a['property']->id, 'channel' => 'booking', 'percent' => 15]);
            ChannelTariff::create(['property_id' => $this->a['property']->id, 'channel' => 'web', 'percent' => -10]);
        });
        $c = $this->connect();

        [$base, $booking] = $this->in(fn () => [
            ChannelMapping::where('kind', 'rate')->where('tariff', 'base')->sole()->channex_id,
            ChannelMapping::where('kind', 'rate')->where('tariff', 'booking')->sole()->channex_id,
        ]);
        $this->in(fn () => $this->assertSame(0, ChannelMapping::where('tariff', 'web')->count()));
        $rates = $this->sim()->last($c->channex_property_id, 'restrictions');
        $this->assertSame('100.00', $this->at($rates, '2027-02-03', 'rate', $base)); // miércoles
        $this->assertSame('115.00', $this->at($rates, '2027-02-03', 'rate', $booking));

        // Cambiar la tarifa del canal apunta los precios para enviarlos.
        $this->in(fn () => ChannelTariff::where('channel', 'booking')->sole()->update(['percent' => 20]));
        $this->in(fn () => $this->assertSame(1, app(ChannelManager::class)->pushPending($c->fresh())));
        $this->assertSame('120.00', $this->at($this->sim()->last($c->channex_property_id, 'restrictions'), '2027-02-03', 'rate', $booking));
    }
    public function test_impago_tras_la_gracia_cierra_la_venta_en_los_canales_y_al_pagar_se_reabre(): void
    {
        $c = $this->connect();
        $entry = DirectoryTenant::find($this->a['tenant']->id);
        $push = fn () => $this->in(fn () => app(ChannelManager::class)->pushPending($c->fresh()));
        $avail = fn () => $this->sim()->last($c->channex_property_id, 'availability');

        // En el mes de gracia, la venta sigue abierta.
        $entry->forceFill(['billing_status' => 'past_due', 'past_due_since' => now()->subDays(10)])->save();
        $push();
        $this->assertFalse($this->in(fn () => $c->fresh()->closed_for_billing));

        // Pasado el mes: disponibilidad 0 en todo el horizonte.
        $entry->forceFill(['past_due_since' => now()->subDays(40)])->save();
        $push();
        $this->assertTrue($this->in(fn () => $c->fresh()->closed_for_billing));
        $this->assertSame(0, $this->at($avail(), '2027-02-01', 'availability'));
        $this->assertSame(0, $this->at($avail(), '2027-03-25', 'availability'));
        $this->assertCount(1, $avail());
        // Mientras siga cerrado, cualquier cambio vuelve a mandar 0.
        $this->in(fn () => app(ChannelManager::class)->touch($c->property_id, 'availability', '2027-02-10', '2027-02-12'));
        $push();
        $this->assertSame(0, $this->at($avail(), '2027-02-11', 'availability'));

        // Pagado: se reabre con la disponibilidad real.
        $entry->forceFill(['billing_status' => 'active', 'past_due_since' => null])->save();
        $push();
        $this->assertFalse($this->in(fn () => $c->fresh()->closed_for_billing));
        $this->assertSame(2, $this->at($avail(), '2027-02-01', 'availability'));
        $this->assertSame(1, $this->at($avail(), '2027-03-01', 'availability'));
        $this->in(fn () => $this->assertSame(2, ChannelEvent::where('message', 'ilike', '%venta%')->count()));
    }
}
