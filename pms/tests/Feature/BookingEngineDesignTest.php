<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Modules\BookingEngine\Models\PromoCode;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Motor de reservas configurable: tarifas con su cancelación, códigos promocionales, aspecto y datos de la tipología. */
class BookingEngineDesignTest extends TestCase
{
    private array $a;
    private string $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        Mail::fake();
        // Doble (100 €, 2 pax), A1 y A2. A1 ocupada del 1 al 4 de marzo.
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);

        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"));
        // Se paga el 30 % al reservar.
        $this->put($this->url("/configuracion/motor-reservas/{$this->a['property']->id}"), ['enabled' => true, 'slug' => 'casa-a', 'deposit_percent' => 30, 'terms' => null])
            ->assertSessionHasNoErrors();
        $this->page = $this->url('/booking-casa-a');
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    /** Estándar (cancelación gratis hasta 3 días antes), no reembolsable (−10 %) y uno que no va a la web. */
    private function plans(): array
    {
        return $this->in(fn () => [
            'std' => RatePlan::create(['property_id' => $this->a['property']->id, 'name' => 'Estándar', 'board' => 'none', 'refundable' => true, 'cancel_days' => 3, 'percent' => 0, 'per_guest' => 0, 'is_default' => true, 'active' => true]),
            'nr' => RatePlan::create(['property_id' => $this->a['property']->id, 'name' => 'No reembolsable', 'board' => 'breakfast', 'refundable' => false, 'percent' => -10, 'per_guest' => 0, 'is_default' => false, 'active' => true]),
            'off' => RatePlan::create(['property_id' => $this->a['property']->id, 'name' => 'Agencias', 'board' => 'none', 'refundable' => true, 'percent' => -20, 'per_guest' => 0, 'is_default' => false, 'active' => true, 'online' => false]),
        ]);
    }

    private function guest(array $extra = []): array
    {
        return [
            'unit_type_id' => $this->a['units'][0]->unit_type_id, 'arrival' => '2027-03-08', 'departure' => '2027-03-10',
            'adults' => 2, 'children' => 0, 'holder_name' => 'Ana Web', 'holder_email' => 'ana@example.com', ...$extra,
        ];
    }

    public function test_cada_habitacion_trae_sus_tarifas_web_con_la_cancelacion(): void
    {
        $this->plans();
        auth()->logout();

        $this->get("{$this->page}?arrival=2027-03-08&departure=2027-03-10&adults=2")->assertOk()->assertInertia(fn ($p) => $p
            ->has('offers', 1)->has('offers.0.rates', 2) // «Agencias» no se vende en la web
            ->where('offers.0.from_nightly', '90.00')
            ->where('offers.0.rates.0.name', 'No reembolsable')->where('offers.0.rates.0.total', '180.00')
            ->where('offers.0.rates.0.cancellation.type', 'non_refundable')->where('offers.0.rates.0.board', 'breakfast')
            ->where('offers.0.rates.0.deposit', '180.00') // no reembolsable: se paga entera
            ->where('offers.0.rates.1.name', 'Estándar')->where('offers.0.rates.1.total', '200.00')->where('offers.0.rates.1.deposit', '60.00')
            ->where('offers.0.rates.1.cancellation', ['type' => 'free_until', 'until' => '2027-03-05'])
            ->where('boards.breakfast', 'Con desayuno'));

        // Llegada en dos días: el plazo de cancelación gratuita ya pasó.
        $this->get("{$this->page}?arrival=2027-02-22&departure=2027-02-24&adults=2")
            ->assertInertia(fn ($p) => $p->where('offers.0.rates.1.cancellation.type', 'late'));
    }

    public function test_se_reserva_con_la_tarifa_elegida(): void
    {
        $plans = $this->plans();
        auth()->logout();

        $res = $this->post($this->page, $this->guest(['rate_plan_id' => $plans['nr']->id]))->assertRedirect();
        $r = $this->in(fn () => Reservation::where('holder_email', 'ana@example.com')->firstOrFail());
        $this->assertSame([$plans['nr']->id, '180.00'], [$r->rate_plan_id, (string) $r->total]);
        $this->assertSame('180.00', $this->in(fn () => (string) GuestPayment::where('reservation_id', $r->id)->value('amount')));
        $this->assertStringContainsString('/pago/', $res->headers->get('Location'));

        // Un plan que no se vende en la web no se puede elegir.
        $this->post($this->page, $this->guest(['rate_plan_id' => $plans['off']->id, 'holder_email' => 'otra@example.com']))->assertSessionHasErrors('rate_plan_id');
    }

    public function test_codigo_promocional(): void
    {
        $this->plans();
        $this->post($this->url("/configuracion/motor-reservas/{$this->a['property']->id}/promociones"), ['code' => 'bienvenida 10', 'percent' => '10,5', 'min_nights' => 2, 'active' => true])
            ->assertSessionHasNoErrors();
        $this->post($this->url("/configuracion/motor-reservas/{$this->a['property']->id}/promociones"), ['code' => 'BIENVENIDA10', 'percent' => 5, 'active' => true])
            ->assertSessionHasErrors('code');
        auth()->logout();

        $this->get($this->page)->assertInertia(fn ($p) => $p->where('has_promos', true));
        $this->get("{$this->page}?arrival=2027-03-08&departure=2027-03-10&adults=2&promo=bienvenida10")->assertInertia(fn ($p) => $p
            ->where('promo.code', 'BIENVENIDA10')->where('promo_error', null)
            ->where('offers.0.rates.1.before', '200.00')->where('offers.0.rates.1.total', '179.00'));

        // Con una noche no vale: se busca igualmente, sin descuento y con el aviso.
        $this->get("{$this->page}?arrival=2027-03-08&departure=2027-03-09&adults=2&promo=BIENVENIDA10")->assertInertia(fn ($p) => $p
            ->where('promo', null)->where('promo_error', 'El código BIENVENIDA10 es para estancias de 2 noches o más.')->where('offers.0.rates.1.before', null));
        $this->get("{$this->page}?arrival=2027-03-08&departure=2027-03-10&promo=NOEXISTE")->assertInertia(fn ($p) => $p->where('promo_error', 'El código promocional NOEXISTE no existe.'));

        $this->post($this->page, $this->guest(['promo_code' => 'BIENVENIDA10']))->assertRedirect();
        $r = $this->in(fn () => Reservation::where('holder_email', 'ana@example.com')->firstOrFail());
        $this->assertSame(['179.00', 'BIENVENIDA10', '89.50'], [(string) $r->total, $r->promo_code, $r->nightly[0]['price']]);
        $this->assertSame(1, $this->in(fn () => PromoCode::firstOrFail()->uses));

        // Un código desactivado ya no se acepta al reservar.
        $this->in(fn () => PromoCode::query()->update(['active' => false]));
        $this->post($this->page, $this->guest(['promo_code' => 'BIENVENIDA10', 'holder_email' => 'b@example.com']))->assertSessionHasErrors('promo_code');
    }

    public function test_aspecto_de_la_pagina_logo_y_portada(): void
    {
        $id = $this->a['property']->id;
        $this->put($this->url("/configuracion/motor-reservas/{$id}/diseno"), [
            'primary' => '#6b3e1f', 'accent' => '#f07a2a', 'background' => '#ffffff', 'font' => 'serif', 'layout' => 'grid',
            'title' => 'El Lagar', 'subtitle' => 'Bienestar y enoturismo', 'phone' => '+34 947 53 04 34', 'email' => 'hotel@example.com', 'website' => 'https://example.com', 'show_badges' => false,
        ])->assertSessionHasNoErrors();
        $this->put($this->url("/configuracion/motor-reservas/{$id}/diseno"), ['primary' => 'rojo', 'accent' => '#f07a2a', 'background' => '#fff', 'font' => 'comic', 'layout' => 'list', 'show_badges' => true])
            ->assertSessionHasErrors(['primary', 'background', 'font']);

        $this->post($this->url("/configuracion/motor-reservas/{$id}/imagen/logo"), ['image' => UploadedFile::fake()->image('logo.png', 900, 300)])->assertSessionHas('success');
        $this->post($this->url("/configuracion/motor-reservas/{$id}/imagen/hero"), ['image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertSessionHasErrors('image');
        auth()->logout();

        $logo = null;
        $this->get($this->page)->assertInertia(function ($p) use (&$logo) {
            $p->where('design.primary', '#6b3e1f')->where('design.font', 'serif')->where('design.layout', 'grid')->where('design.title', 'El Lagar')
                ->where('design.show_badges', false)->where('design.hero', null);
            $logo = $p->toArray()['props']['design']['logo'];
        });
        $this->assertMatchesRegularExpression('#^/booking-media/[0-9a-f-]{36}/logo-[a-z0-9]{12}\.webp$#', $logo);
        $img = $this->get($this->url($logo))->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertSame(600, getimagesizefromstring($img->getContent())[0]); // reducido a 600 px

        // Otro nombre de fichero, u otro cliente: no existe.
        $this->get($this->url(preg_replace('/logo-[a-z0-9]{12}/', 'logo-aaaaaaaaaaaa', $logo)))->assertNotFound();
        $this->makeTenantWithData('b');
        $this->get("http://b.pms.test{$logo}")->assertNotFound();

        // Al quitarlo desaparece.
        $this->actingAs($this->a['user'])->delete($this->url("/configuracion/motor-reservas/{$id}/imagen/logo"))->assertSessionHas('success');
        $this->get($this->url($logo))->assertNotFound();
    }

    public function test_m2_y_servicios_de_la_tipologia(): void
    {
        $type = $this->a['units'][0]->unit_type_id;
        $base = ['name' => 'Doble', 'capacity' => 2, 'base_rate' => 100];
        $this->put($this->url("/configuracion/tipologias/{$type}"), [...$base, 'size_m2' => 20, 'amenities' => ['jacuzzi', 'wifi', 'jacuzzi', 'non_smoking']])->assertSessionHasNoErrors();
        $this->put($this->url("/configuracion/tipologias/{$type}"), [...$base, 'amenities' => ['helipuerto']])->assertSessionHasErrors('amenities.0');
        auth()->logout();

        // Los servicios salen en el orden del catálogo.
        $this->get("{$this->page}?arrival=2027-03-08&departure=2027-03-10")->assertInertia(fn ($p) => $p
            ->where('offers.0.size_m2', 20)->where('offers.0.amenities', ['wifi', 'jacuzzi', 'non_smoking'])
            ->where('amenities.jacuzzi', 'Bañera de hidromasaje')->has('offers.0.rates', 1)->where('offers.0.rates.0.name', 'Tarifa estándar'));
    }

    public function test_otro_cliente_no_toca_los_codigos(): void
    {
        $this->post($this->url("/configuracion/motor-reservas/{$this->a['property']->id}/promociones"), ['code' => 'VERANO', 'percent' => 10, 'active' => true]);
        $promo = $this->in(fn () => PromoCode::firstOrFail());
        $b = $this->makeTenantWithData('b');

        $this->actingAs($b['user'])->delete("http://b.pms.test/configuracion/motor-reservas/promociones/{$promo->id}")->assertNotFound();
        $this->assertSame(1, $this->in(fn () => PromoCode::count()));
    }
}
