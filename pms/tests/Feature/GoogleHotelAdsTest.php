<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Channels\Channex\ChannexApi;
use App\Modules\Channels\Models\ChannelConnection;
use App\Modules\Channels\Models\SalesChannel;
use App\Modules\Channels\SalesChannels;
use App\Modules\Properties\Models\UnitPhoto;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Google Hotel Ads (vía Channex): ficha completa antes de conectar, datos a Channex y reservas desde Google. */
class GoogleHotelAdsTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        Mail::fake();
        config(['services.channex.api_key' => null]);
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $this->actingAs($this->a['user']);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    /** Motor de reservas activo (cuenta de cobro simulada) con condiciones. */
    private function bookingEngine(): void
    {
        $entity = $this->a['property']->legal_entity_id;
        $this->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"))->assertSessionHas('success');
        $this->put($this->url("/configuracion/motor-reservas/{$this->a['property']->id}"), ['enabled' => true, 'slug' => 'casa-a', 'deposit_percent' => 100, 'terms' => 'Cancelación gratuita hasta 3 días antes.'])
            ->assertSessionHasNoErrors();
    }

    private function completeProperty(): void
    {
        $p = $this->a['property'];
        $this->put($this->url("/configuracion/alojamientos/{$p->id}"), [
            'name' => $p->name, 'type' => 'hotel', 'legal_entity_id' => $p->legal_entity_id, 'address' => 'Calle Mayor 12', 'city' => 'Burgos',
            'postal_code' => '09003', 'latitude' => '42.343900', 'longitude' => '-3.696900',
            'description' => 'Casa rural con encanto junto al casco histórico, habitaciones amplias y desayuno casero.',
        ])->assertSessionHasNoErrors();
        $this->in(function () use ($p) {
            $p->refresh()->forceFill(['booking_design' => ['phone' => '+34 947 000 000', 'email' => 'reservas@casa-a.test']])->save();
            UnitPhoto::create(['unit_id' => $this->a['units'][0]->id, 'sort' => 0, 'width' => 800, 'height' => 600, 'size' => 1000]);
            \App\Modules\Rates\Models\RatePlan::create(['property_id' => $p->id, 'name' => 'Estándar', 'board' => 'none', 'refundable' => true, 'percent' => 0, 'per_guest' => 0, 'is_default' => true, 'active' => true, 'online' => true, 'sort' => 0]);
        });
    }

    public function test_no_se_conecta_sin_la_ficha_completa_y_despues_manda_los_datos_a_channex(): void
    {
        $p = $this->a['property'];
        $this->post($this->url("/configuracion/canales/{$p->id}/ventas/google"))->assertSessionHas('error', fn ($e) => str_contains($e, 'ubicación en el mapa') && str_contains($e, 'fotos'));
        $this->in(fn () => $this->assertSame(0, SalesChannel::count()));

        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $page) => $page
            ->where('channels.properties.0.sales.5.code', 'google')
            ->where('channels.properties.0.sales.5.google.checklist.1.ok', false));

        // Coordenadas: las dos o ninguna.
        $this->put($this->url("/configuracion/alojamientos/{$p->id}"), ['name' => $p->name, 'type' => 'hotel', 'legal_entity_id' => $p->legal_entity_id, 'latitude' => '42.3'])
            ->assertSessionHasErrors('longitude');

        $this->bookingEngine();
        $this->completeProperty();
        $this->post($this->url("/configuracion/canales/{$p->id}/ventas/google"))->assertSessionHas('success');
        $this->in(function () use ($p) {
            $this->assertSame('active', SalesChannel::where('code', 'google')->sole()->active ? 'active' : 'inactive');
            $sent = app(ChannexApi::class)->last(ChannelConnection::sole()->channex_property_id, 'property');
            $this->assertSame(['Calle Mayor 12', 'Burgos', '09003', '42.343900', '-3.696900', '+34 947 000 000'], [$sent['address'], $sent['city'], $sent['zip_code'], $sent['latitude'], $sent['longitude'], $sent['phone']]);
            $this->assertStringContainsString('desayuno casero', $sent['content']['description']);
            $this->assertStringStartsWith('http://a.pms.test/fotos/', $sent['content']['photos'][0]['url']);
        });

        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $page) => $page
            ->where('channels.properties.0.sales.5.status', 'active')
            ->where('channels.properties.0.sales.5.google.booking_link', 'http://a.pms.test/booking-casa-a?arrival=(CHECKIN_DATE)&departure=(CHECKOUT_DATE)&adults=(ADULTS)&src=google'));
        $this->assertSame('google', SalesChannels::codeOf('Google Hotel Search'));
        $this->assertSame('google', SalesChannels::codeOf('GHA'));
    }

    public function test_las_reservas_que_llegan_desde_google_se_marcan(): void
    {
        $this->bookingEngine();
        auth()->logout();
        $guest = ['unit_type_id' => $this->a['units'][0]->unit_type_id, 'arrival' => '2027-03-10', 'departure' => '2027-03-12', 'adults' => 2, 'children' => 0, 'holder_name' => 'Ana Google', 'holder_email' => 'ana@example.com', 'holder_phone' => '600000000', 'accept' => true];

        $this->get($this->url('/booking-casa-a?arrival=2027-03-10&departure=2027-03-12&adults=2&src=google'))->assertOk();
        $this->post($this->url('/booking-casa-a'), $guest)->assertSessionHasNoErrors()->assertRedirect();
        $this->in(fn () => $this->assertSame(['web', 'Google'], [Reservation::where('holder_name', 'Ana Google')->sole()->channel, Reservation::where('holder_name', 'Ana Google')->sole()->channel_ref]));

        // Sin venir de Google, sin marca.
        $this->flushSession();
        $this->get($this->url('/booking-casa-a'))->assertOk();
        $this->post($this->url('/booking-casa-a'), ['holder_name' => 'Ana Directa', 'arrival' => '2027-03-14', 'departure' => '2027-03-16'] + $guest)->assertRedirect();
        $this->in(fn () => $this->assertNull(Reservation::where('holder_name', 'Ana Directa')->sole()->channel_ref));

        $this->actingAs($this->a['user'])->get($this->url('/configuracion'))->assertInertia(fn (Assert $page) => $page
            ->where('channels.properties.0.sales.5.stats.reservations', 1));
    }
}
