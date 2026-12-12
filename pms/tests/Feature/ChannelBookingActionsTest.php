<?php

namespace Tests\Feature;

use App\Modules\Channels\BookingActions;
use App\Modules\Channels\BookingImporter;
use App\Modules\Channels\ChannelError;
use App\Modules\Channels\ChannelManager;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Channex\SimulatedChannex;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\ChannelEvent;
use App\Modules\Channels\Models\ChannelMapping;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/**
 * Lo que se le comunica al canal de una reserva de OTA (avisos de Booking.com)
 * y los cambios hechos en el PMS que hay que repetir a mano en la OTA.
 */
class ChannelBookingActionsTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-01 10:00:00');
        config(['services.channex.api_key' => null, 'services.channex.horizon' => 60]);
        $this->a = $this->makeTenantWithData('a'); // Doble, A1 y A2; reserva en A1 del 1 al 4 de marzo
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

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    /** Conecta el alojamiento e importa una reserva de la OTA (del 10 al 13 de febrero). */
    private function import(string $ota = 'Booking.com', array $over = []): Reservation
    {
        $conn = $this->in(fn () => app(ChannelManager::class)->connect($this->a['property']));
        $this->enqueue($conn, ['ota' => $ota] + $over);
        $this->pull($conn);

        return $this->in(fn () => Reservation::where('channel_booking_id', 'bk-1:0')->firstOrFail());
    }

    private function enqueue(ChannelConnection $c, array $over = []): void
    {
        $room = $this->in(fn () => ChannelMapping::where('property_id', $c->property_id)->where('kind', 'room')->value('channex_id'));
        $arrival = $over['arrival'] ?? '2027-02-10';
        $departure = $over['departure'] ?? '2027-02-13';
        $this->sim()->enqueue($c->channex_property_id, array_replace([
            'booking_id' => 'bk-1', 'status' => 'new', 'ota' => 'Booking.com', 'ota_code' => '4455667788',
            'arrival' => $arrival, 'departure' => $departure, 'amount' => '345.50', 'currency' => 'EUR',
            'notes' => null, 'payment_collect' => 'property',
            'customer' => ['name' => 'Emma Schmidt', 'email' => 'emma@example.com', 'phone' => null],
            'rooms' => [['room_type_id' => $room, 'rate_plan_id' => null, 'arrival' => $arrival, 'departure' => $departure, 'adults' => 2, 'children' => 0, 'amount' => '345.50']],
        ], $over));
    }

    private function pull(?ChannelConnection $c = null): void
    {
        $this->in(fn () => app(BookingImporter::class)->pull(($c ?? ChannelConnection::firstOrFail())->fresh()));
    }

    private function fresh(Reservation $r): Reservation
    {
        return $this->in(fn () => $r->fresh());
    }

    public function test_un_cambio_de_fechas_hecho_aqui_queda_apuntado_para_hacerlo_en_el_canal(): void
    {
        $r = $this->import();
        $this->assertNull($r->channel_notice);

        $this->actingAs($this->a['user'])->patch($this->url("/reservations/{$r->id}/move"), [
            'unit_id' => $r->unit_id, 'arrival' => '2027-02-11', 'departure' => '2027-02-14',
        ])->assertSessionHasNoErrors();

        $r = $this->fresh($r);
        $this->assertSame('2027-02-10', $r->channel_notice['ota']['arrival']);
        $this->assertSame('Recepción', $r->channel_notice['by']);
        $ui = $this->in(fn () => app(BookingActions::class)->forUi($r));
        $this->assertCount(1, $ui['notice']['lines']);
        $this->assertStringContainsString('Booking.com, del 10/02/2027 al 13/02/2027', $ui['notice']['lines'][0]);
        $this->assertStringContainsString('aquí, del 11/02/2027 al 14/02/2027', $ui['notice']['lines'][0]);

        // Un segundo cambio conserva lo que tiene el canal; volver a las fechas del canal quita el aviso.
        $this->actingAs($this->a['user'])->patch($this->url("/reservations/{$r->id}/move"), ['unit_id' => $r->unit_id, 'arrival' => '2027-02-12', 'departure' => '2027-02-14']);
        $this->assertSame('2027-02-10', $this->fresh($r)->channel_notice['ota']['arrival']);
        $this->actingAs($this->a['user'])->patch($this->url("/reservations/{$r->id}/move"), ['unit_id' => $r->unit_id, 'arrival' => '2027-02-10', 'departure' => '2027-02-13']);
        $this->assertNull($this->fresh($r)->channel_notice);

        // Cambiar de unidad dentro de la misma tipología no afecta al canal.
        $other = collect($this->a['units'])->first(fn ($u) => $u->id !== $r->unit_id);
        $this->actingAs($this->a['user'])->patch($this->url("/reservations/{$r->id}/move"), ['unit_id' => $other->id, 'arrival' => '2027-02-10', 'departure' => '2027-02-13'])->assertSessionHasNoErrors();
        $this->assertNull($this->fresh($r)->channel_notice);
    }

    public function test_el_aviso_se_quita_al_marcarlo_hecho_o_al_llegar_la_modificacion_del_canal(): void
    {
        $r = $this->import();
        $this->actingAs($this->a['user'])->patch($this->url("/reservations/{$r->id}/move"), ['unit_id' => $r->unit_id, 'arrival' => '2027-02-11', 'departure' => '2027-02-14']);
        $this->assertNotNull($this->fresh($r)->channel_notice);

        // Aparece en Configuración → Canales.
        $this->in(fn () => $this->assertCount(1, app(BookingActions::class)->pending([$this->a['property']->id])));
        $this->actingAs($this->a['user'])->get($this->url('/settings?tab=channels'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('channels.properties.0.to_fix.0.code', $r->code));

        $this->actingAs($this->a['user'])->delete($this->url("/reservations/{$r->id}/channel-notice"))->assertSessionHas('success');
        $this->assertNull($this->fresh($r)->channel_notice);

        // Otro cambio aquí y luego el huésped lo cambia en la OTA: manda el canal.
        $this->actingAs($this->a['user'])->patch($this->url("/reservations/{$r->id}/move"), ['unit_id' => $r->unit_id, 'arrival' => '2027-02-12', 'departure' => '2027-02-15']);
        $this->assertNotNull($this->fresh($r)->channel_notice);
        $this->enqueue($this->in(fn () => ChannelConnection::firstOrFail()), ['status' => 'modified', 'arrival' => '2027-02-12', 'departure' => '2027-02-15']);
        $this->pull();
        $r = $this->fresh($r);
        $this->assertNull($r->channel_notice);
        $this->assertSame('2027-02-12', $r->arrival->toDateString());
    }

    public function test_cancelar_aqui_una_reserva_de_ota_avisa_de_que_sigue_activa_en_el_canal(): void
    {
        $r = $this->import('Airbnb');
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/cancel"))->assertSessionHas('success');

        $r = $this->fresh($r);
        $this->assertSame('active', $r->channel_notice['ota']['state']);
        $lines = $this->in(fn () => app(BookingActions::class)->describe($r));
        $this->assertSame(['Cancelada aquí, pero en Airbnb sigue activa: cancélala también en el canal.'], $lines);

        // Las reservas directas no tienen canal al que avisar.
        $direct = $this->a['reservation'];
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$direct->id}/cancel"));
        $this->assertNull($this->fresh($direct)->channel_notice);
    }

    public function test_no_presentado_en_booking_se_comunica_al_canal(): void
    {
        $r = $this->import();

        // Antes del día de llegada no se puede.
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/no-show"), ['report' => true])->assertSessionHasErrors();
        $this->assertSame('confirmed', $this->fresh($r)->status);

        $this->travelTo('2027-02-11 09:00:00');
        $detail = $this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$r->id}"))->assertOk()->json('ota');
        $this->assertTrue($detail['no_show']['report']);

        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/no-show"), ['report' => true, 'waived_fees' => true])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $r = $this->fresh($r);
        $this->assertSame('no_show', $r->status);
        $this->assertNull($r->channel_notice); // ya lo sabe el canal
        $this->assertSame([['report' => 'no_show', 'body' => ['no_show_report' => ['waived_fees' => true]]]], $this->sim()->reports('bk-1'));
        $this->in(fn () => $this->assertSame('ok', ChannelEvent::where('kind', 'report_no_show')->value('status')));
    }

    public function test_pasadas_48_horas_el_no_presentado_ya_no_se_comunica(): void
    {
        $r = $this->import();
        $this->travelTo('2027-02-12 10:00:00');

        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/no-show"), ['report' => true])->assertSessionHasErrors('channel');
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/no-show"), ['report' => false])->assertSessionHasNoErrors();

        $r = $this->fresh($r);
        $this->assertSame('no_show', $r->status);
        $this->assertSame([], $this->sim()->reports('bk-1'));
        $this->assertSame('active', $r->channel_notice['ota']['state']); // queda por hacer en Booking.com
    }

    public function test_no_presentado_en_otros_canales_y_reservas_directas(): void
    {
        $r = $this->import('Airbnb');
        $this->travelTo('2027-02-10 20:00:00');

        // Airbnb no admite el aviso por Channex: se marca aquí y queda apuntado para hacerlo en Airbnb.
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/no-show"), ['report' => true])->assertSessionHasErrors('channel');
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/no-show"))->assertSessionHasNoErrors();
        $r = $this->fresh($r);
        $this->assertSame('no_show', $r->status);
        $this->assertSame(['Marcada aquí como no presentada: márcala también en Airbnb.'], $this->in(fn () => app(BookingActions::class)->describe($r)));

        // Una reserva directa también se puede marcar (desde su día de llegada).
        $this->travelTo('2027-03-01 22:00:00');
        $direct = $this->a['reservation'];
        $this->assertSame(['allowed' => true, 'report' => false], $this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$direct->id}"))->json('ota.no_show'));
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$direct->id}/no-show"))->assertSessionHasNoErrors();
        $direct = $this->fresh($direct);
        $this->assertSame('no_show', $direct->status);
        $this->assertNull($direct->channel_notice);
    }

    public function test_tarjeta_no_valida_y_cancelacion_por_ese_motivo(): void
    {
        $r = $this->import();

        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/invalid-card"))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNotNull($this->fresh($r)->card_invalid_at);
        $this->assertSame('invalid_card', $this->sim()->reports('bk-1')[0]['report']);
        // Solo una vez.
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/invalid-card"))->assertSessionHasErrors('channel');

        // El huésped tiene 24 horas para dar otra tarjeta.
        $this->travelTo('2027-02-02 09:00:00');
        $ui = $this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$r->id}"))->json('ota.cancel_invalid_card');
        $this->assertFalse($ui['allowed']);
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/cancel-invalid-card"))->assertSessionHasErrors('channel');
        $this->assertSame('confirmed', $this->fresh($r)->status);

        $this->travelTo('2027-02-02 10:30:00');
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/cancel-invalid-card"))->assertSessionHasNoErrors();
        $r = $this->fresh($r);
        $this->assertSame('cancelled', $r->status);
        $this->assertNull($r->channel_notice);
        $this->assertSame(['invalid_card', 'cancel_due_invalid_card'], array_column($this->sim()->reports('bk-1'), 'report'));
    }

    public function test_los_avisos_son_solo_de_booking(): void
    {
        $r = $this->import('Expedia');
        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/invalid-card"))->assertSessionHasErrors('channel');
        $this->assertSame([], $this->sim()->reports('bk-1'));
        $this->assertNull($this->actingAs($this->a['user'])->getJson($this->url("/reservations/{$r->id}"))->json('ota.invalid_card'));
    }

    public function test_un_rechazo_de_channex_no_cambia_nada(): void
    {
        // Antes de la primera petición: el controlador se reutiliza entre peticiones.
        $this->app->instance(ChannexApi::class, new class extends SimulatedChannex
        {
            public function reportBooking(string $bookingId, string $report, array $body = []): void
            {
                throw new ChannelError('Channex respondió 422: method_not_supported');
            }
        });
        $r = $this->import();

        $this->actingAs($this->a['user'])->post($this->url("/reservations/{$r->id}/invalid-card"))
            ->assertSessionHasErrors(['channel' => 'Booking.com no lo ha aceptado: Channex respondió 422: method_not_supported']);
        $this->assertNull($this->fresh($r)->card_invalid_at);
        $this->in(fn () => $this->assertSame('error', ChannelEvent::where('kind', 'report_invalid_card')->value('status')));
    }

    public function test_otro_cliente_no_puede_tocar_la_reserva(): void
    {
        $r = $this->import();
        $b = $this->makeTenantWithData('b');
        \App\Directory\Models\DirectoryTenant::create(['id' => $b['tenant']->id, 'slug' => 'b', 'name' => 'B', 'cell_id' => config('cells.id')]);

        $this->actingAs($b['user'])->post("http://b.pms.test/reservations/{$r->id}/invalid-card")->assertNotFound();
        $this->assertSame([], $this->sim()->reports('bk-1'));
    }
}
