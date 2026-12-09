<?php

namespace Tests\Feature;

use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Channex\ChannexClient;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\SalesChannel;
use App\Modules\Channels\SalesChannels;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Configuración → Canales: conectar Booking.com, Expedia… desde el PMS. */
class SalesChannelsTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.channex.api_key' => null]);
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test/configuracion/canales/{$this->a['property']->id}{$path}";
    }

    public function test_conectar_un_canal_en_modo_simulado_da_de_alta_el_alojamiento_en_channex(): void
    {
        $this->actingAs($this->a['user']);
        $this->post($this->url('/ventas/booking'))->assertSessionHasErrors('external_id');
        $this->post($this->url('/ventas/booking'), ['external_id' => '12 34'])->assertSessionHasErrors('external_id');
        $this->post($this->url('/ventas/tripadvisor'), ['external_id' => '1'])->assertNotFound();

        $this->post($this->url('/ventas/booking'), ['external_id' => '1234567'])->assertSessionHas('success');
        $this->in(function () {
            // Sin pasar por la conexión avanzada: el alojamiento ya está en Channex.
            $this->assertTrue(ChannelConnection::where('property_id', $this->a['property']->id)->exists());
            $row = SalesChannel::sole();
            $this->assertSame(['booking', '1234567', true], [$row->code, $row->external_id, $row->active]);
        });
        // Un segundo canal reutiliza la conexión.
        $this->post($this->url('/ventas/airbnb'), ['external_id' => '998877'])->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(1, ChannelConnection::count()));

        $this->get('http://a.pms.test/configuracion')->assertInertia(fn ($p) => $p
            ->where('channels.properties.0.sales.0.code', 'booking')->where('channels.properties.0.sales.0.status', 'active')
            ->where('channels.properties.0.sales.0.external_id', '1234567')->where('channels.properties.0.sales.0.stats.reservations', 0)
            ->where('channels.properties.0.sales.1.status', 'none')->where('channels.properties.0.sales.2.status', 'active')
            ->where('channels.properties.0.sales.3.stats', null));

        $this->delete($this->url('/ventas/booking'))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(['airbnb'], SalesChannel::pluck('code')->all()));
    }

    public function test_quien_no_configura_no_puede_conectar_canales(): void
    {
        $clerk = $this->in(fn () => \App\Models\User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($clerk)
            ->post($this->url('/ventas/booking'), ['external_id' => '1234567'])->assertForbidden();
    }

    public function test_con_channex_de_verdad_abre_su_pagina_de_conexion_y_lee_el_estado(): void
    {
        $this->app->bind(ChannexApi::class, fn () => new ChannexClient('clave', 'https://staging.channex.io/api/v1'));
        $n = 0;
        Http::fake([
            'staging.channex.io/api/v1/properties' => Http::response(['data' => ['id' => 'prop-1']]),
            'staging.channex.io/api/v1/room_types' => fn () => Http::response(['data' => ['id' => 'room-'.(++$n)]]),
            'staging.channex.io/api/v1/rate_plans' => fn () => Http::response(['data' => ['id' => 'rate-'.(++$n)]]),
            'staging.channex.io/api/v1/auth/one_time_token' => Http::response(['data' => ['token' => 'tok-1']]),
            'staging.channex.io/api/v1/channels?*' => Http::response(['data' => [
                ['id' => 'ch-1', 'attributes' => ['channel' => 'BookingCom', 'title' => 'Booking.com El Pajar', 'is_active' => true]],
                ['id' => 'ch-2', 'attributes' => ['channel' => 'Expedia', 'title' => 'Expedia', 'is_active' => false]],
                ['id' => 'ch-3', 'attributes' => ['channel' => 'Hostelworld', 'title' => 'HW', 'is_active' => true]],
            ]]),
            'staging.channex.io/api/v1/channels/ch-1/deactivate' => Http::response(['data' => []]),
            'staging.channex.io/*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($this->a['user'])->post($this->url('/ventas/booking'))->assertSessionHas('channel_iframe');
        $iframe = session('channel_iframe');
        $this->assertSame('Booking.com', $iframe['label']);
        $this->assertStringStartsWith('https://staging.channex.io/auth/exchange?', $iframe['url']);
        parse_str(parse_url($iframe['url'], PHP_URL_QUERY), $q);
        $this->assertSame(['tok-1', 'headless', '/channels', 'prop-1', 'BDC'], [$q['oauth_session_key'], $q['app_mode'], $q['redirect_to'], $q['property_id'], $q['channels']]);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'auth/one_time_token') && $r['one_time_token']['property_id'] === 'prop-1' && $r->header('user-api-key') === ['clave']);

        // Al cerrar la página se trae el estado; lo que no es un canal ofrecido se ignora.
        $this->post($this->url('/ventas/actualizar'))->assertSessionHas('success');
        $this->in(fn () => $this->assertSame(['booking' => true, 'expedia' => false], SalesChannel::orderBy('code')->pluck('active', 'code')->all()));

        $this->delete($this->url('/ventas/booking'))->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'channels/ch-1/deactivate'));
        $this->in(fn () => $this->assertFalse(SalesChannel::where('code', 'booking')->sole()->active));
    }

    public function test_reconoce_el_canal_por_el_nombre_que_da_channex(): void
    {
        $this->assertSame('booking', SalesChannels::codeOf('BookingCom'));
        $this->assertSame('booking', SalesChannels::codeOf('Booking.com'));
        $this->assertSame('booking', SalesChannels::codeOf('BDC'));
        $this->assertSame('airbnb', SalesChannels::codeOf('AirBNB'));
        $this->assertSame('vrbo', SalesChannels::codeOf('HomeAway'));
        $this->assertSame('expedia', SalesChannels::codeOf('Expedia Partner Central'));
        $this->assertNull(SalesChannels::codeOf('Hostelworld'));
        $this->assertNull(SalesChannels::codeOf('Expo hotel')); // «exp» solo cuenta como palabra
    }
}
