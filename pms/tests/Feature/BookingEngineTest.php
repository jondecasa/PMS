<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Modules\BookingEngine\BookingConfirmedMail;
use App\Modules\BookingEngine\BookingEngine;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Properties\Models\Property;
use App\Modules\Rates\Models\RateSeason;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Motor de reservas público: búsqueda, reserva pendiente de pago, pago, caducidad y estilo por cliente. */
class BookingEngineTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        Mail::fake();
        // Doble (100 €, 2 pax), A1 y A2. A1 ocupada del 1 al 4 de marzo.
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);

        // Cuenta de cobro de la sociedad (Stripe simulado) y motor activo.
        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"))->assertSessionHas('success');
        $this->put($this->url("/configuracion/motor-reservas/{$this->a['property']->id}"), ['enabled' => true, 'slug' => 'casa-a', 'deposit_percent' => 100, 'terms' => null])
            ->assertSessionHasNoErrors();
        auth()->logout();
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function guest(array $extra = []): array
    {
        return [
            'unit_type_id' => $this->a['units'][0]->unit_type_id, 'arrival' => '2027-03-01', 'departure' => '2027-03-03',
            'adults' => 2, 'children' => 0, 'holder_name' => 'Ana Web', 'holder_email' => 'Ana@Example.com', 'holder_phone' => '600000000', ...$extra,
        ];
    }

    /** Reserva en la web y devuelve el token del enlace de pago. */
    private function book(array $extra = []): string
    {
        $res = $this->post($this->url('/booking-casa-a'), $this->guest($extra));
        $res->assertRedirect();
        $this->assertMatchesRegularExpression('#/pago/([A-Za-z0-9]{48})$#', $res->headers->get('Location'));

        return substr($res->headers->get('Location'), -48);
    }

    public function test_busqueda_con_precio_disponibilidad_y_restricciones(): void
    {
        // Sin login y con un solo alojamiento, /booking lleva a su página.
        $this->get($this->url('/booking'))->assertRedirect('/booking-casa-a');

        $this->get($this->url('/booking-casa-a?arrival=2027-03-01&departure=2027-03-03&adults=2'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Booking')->where('property.name', 'Alojamiento a')->where('payable', true)
                ->has('offers', 1)->where('offers.0.name', 'Doble')->where('offers.0.available', 1) // A1 ocupada
                ->where('offers.0.total', '200.00')->where('offers.0.nightly', '100.00')->where('offers.0.deposit', '200.00'));

        // Más personas que la capacidad: no hay oferta. Fecha pasada: error.
        $this->get($this->url('/booking-casa-a?arrival=2027-03-10&departure=2027-03-12&adults=3'))->assertInertia(fn ($p) => $p->has('offers', 0));
        $this->get($this->url('/booking-casa-a?arrival=2027-02-01&departure=2027-02-03'))->assertInertia(fn ($p) => $p->where('offers', null)->where('search_error', 'La llegada no puede ser anterior a hoy.'));

        // Estancia mínima de temporada: la oferta sale, con el motivo, y no se puede reservar.
        $this->in(fn () => RateSeason::create(['property_id' => $this->a['property']->id, 'name' => 'Puente', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-20', 'min_stay' => 3]));
        $this->get($this->url('/booking-casa-a?arrival=2027-03-10&departure=2027-03-12'))->assertInertia(fn ($p) => $p->has('offers.0.violations', 1));
        $this->post($this->url('/booking-casa-a'), $this->guest(['arrival' => '2027-03-10', 'departure' => '2027-03-12']))->assertSessionHasErrors('restrictions');

        // Desactivado o inexistente: 404.
        $this->get($this->url('/booking-otro'))->assertNotFound();
    }

    public function test_reserva_pendiente_pago_confirmacion_y_email(): void
    {
        $token = $this->book(['notes' => 'Llegamos tarde']);

        $r = $this->in(fn () => Reservation::where('channel', 'web')->firstOrFail());
        $this->assertSame([Reservation::PENDING, $this->a['units'][1]->id, 'ana@example.com', '200.00'], [$r->status, $r->unit_id, $r->holder_email, (string) $r->total]);
        $this->assertSame('2027-02-20 12:30:00', $r->hold_expires_at->toDateTimeString());
        Mail::assertNothingSent();

        // La unidad queda guardada: la última Doble ya no se ofrece ni se puede reservar.
        $this->get($this->url('/booking-casa-a?arrival=2027-03-01&departure=2027-03-03'))->assertInertia(fn ($p) => $p->has('offers', 0));
        $this->post($this->url('/booking-casa-a'), $this->guest())->assertSessionHasErrors('booking');
        $this->in(fn () => $this->assertThrows(fn () => app(CreateReservation::class)->handle(['unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-02', 'departure' => '2027-03-03', 'holder_name' => 'Recepción']),
            \App\Modules\Reservations\Exceptions\UnitNotAvailable::class));

        $this->get($this->url("/pago/{$token}"))->assertInertia(fn ($p) => $p->component('GuestPay')->where('booking.code', $r->code)->where('booking.status', 'pending')->where('payment.amount', '200.00'));
        $this->post($this->url("/pago/{$token}/simulado"), ['result' => 'ok'])->assertRedirect();

        $r = $this->in(fn () => $r->fresh());
        $this->assertSame([Reservation::CONFIRMED, null, '200.00'], [$r->status, $r->hold_expires_at, (string) $r->paid]);
        $this->in(fn () => $this->assertSame('online', \App\Modules\Reservations\Models\Payment::where('reservation_id', $r->id)->value('method')));
        Mail::assertSent(BookingConfirmedMail::class, fn ($m) => $m->hasTo('ana@example.com') && $m->reservation->is($r));
        $this->get($this->url("/pago/{$token}"))->assertInertia(fn ($p) => $p->where('booking.status', 'confirmed')->where('payment.status', 'paid'));

        $text = $this->in(fn () => (new BookingConfirmedMail($r->fresh(['property', 'unit.unitType'])))->render());
        $this->assertStringContainsString($r->code, $text);
        $this->assertStringContainsString('Doble', $text);
        $this->assertStringContainsString('Llegamos tarde', $text);
    }

    public function test_paga_solo_el_porcentaje_y_las_condiciones_se_aceptan(): void
    {
        $this->in(fn () => $this->a['property']->forceFill(['booking_deposit_percent' => 30, 'booking_terms' => 'Sin devolución.'])->save());

        $this->post($this->url('/booking-casa-a'), $this->guest())->assertSessionHasErrors('accept');
        $token = $this->book(['accept' => '1']);

        $this->in(fn () => $this->assertSame('60.00', (string) GuestPayment::firstOrFail()->amount));
        $this->post($this->url("/pago/{$token}/simulado"), ['result' => 'ok']);
        $r = $this->in(fn () => Reservation::where('channel', 'web')->firstOrFail());
        $this->assertSame([Reservation::CONFIRMED, '60.00'], [$r->status, (string) $r->paid]);
    }

    public function test_sin_pagar_a_tiempo_se_cancela_y_un_pago_rechazado_se_puede_reintentar(): void
    {
        $token = $this->book();
        $this->post($this->url("/pago/{$token}/simulado"), ['result' => 'ko']);
        $this->get($this->url("/pago/{$token}"))->assertInertia(fn ($p) => $p->where('payment.status', 'failed')->where('booking.status', 'pending'));

        // Reintento: enlace nuevo con el mismo plazo.
        $res = $this->post($this->url("/pago/{$token}/reintentar"));
        $retry = substr($res->headers->get('Location'), -48);
        $this->assertNotSame($token, $retry);
        $this->in(fn () => $this->assertSame(2, GuestPayment::count()));

        // A los 31 minutos, sin pagar: cancelada, enlace caducado y unidad libre.
        $this->travel(31)->minutes();
        $this->artisan('booking:expire')->assertSuccessful();
        $r = $this->in(fn () => Reservation::where('channel', 'web')->firstOrFail());
        $this->assertSame(Reservation::CANCELLED, $r->status);
        $this->get($this->url("/pago/{$retry}"))->assertInertia(fn ($p) => $p->where('payment.status', 'expired'));
        $this->get($this->url('/booking-casa-a?arrival=2027-03-01&departure=2027-03-03'))->assertInertia(fn ($p) => $p->where('offers.0.available', 1));
    }

    public function test_pago_que_llega_tarde_recupera_la_reserva_o_se_devuelve(): void
    {
        $token = $this->book();
        $this->travel(31)->minutes();
        $this->in(fn () => app(BookingEngine::class)->expire());

        // Unidad aún libre: el pago tardío la recupera.
        $p = $this->in(fn () => GuestPayment::firstOrFail());
        $this->in(fn () => $p->forceFill(['status' => 'pending'])->save()); // la pasarela confirma después de caducar
        $this->in(fn () => app(\App\Modules\Payments\GuestPayments::class)->confirm($p, ['simulated_result' => 'ok']));
        $this->assertSame(Reservation::CONFIRMED, $this->in(fn () => Reservation::where('channel', 'web')->value('status')));

        // Segunda reserva que caduca y cuya unidad ocupa recepción: el pago se devuelve.
        $this->in(fn () => Reservation::where('channel', 'web')->update(['status' => Reservation::CANCELLED]));
        $this->book(['arrival' => '2027-03-05', 'departure' => '2027-03-07']);
        $this->travel(31)->minutes();
        $this->in(fn () => app(BookingEngine::class)->expire());
        $late = $this->in(fn () => Reservation::where('channel', 'web')->where('arrival', '2027-03-05')->firstOrFail());
        $this->in(fn () => app(CreateReservation::class)->handle(['unit_id' => $late->unit_id, 'arrival' => '2027-03-05', 'departure' => '2027-03-06', 'holder_name' => 'Walk-in']));
        $p2 = $this->in(fn () => GuestPayment::where('reservation_id', $late->id)->firstOrFail());
        $this->in(fn () => $p2->forceFill(['status' => 'pending'])->save());
        $this->in(fn () => app(\App\Modules\Payments\GuestPayments::class)->confirm($p2, ['simulated_result' => 'ok']));

        $this->assertSame([Reservation::CANCELLED, '0.00'], $this->in(fn () => [$late->fresh()->status, (string) $late->fresh()->paid]));
        $this->assertSame('240.00', $this->in(fn () => (string) $p2->fresh()->refunded_amount)); // viernes y sábado: +20 %
    }

    public function test_configuracion_solo_se_activa_con_cuenta_de_cobro_y_valida_la_direccion(): void
    {
        $this->actingAs($this->a['user']);
        $other = $this->in(fn () => Property::create(['name' => 'Otra Casa', 'legal_entity_id' => null]));
        $this->assertSame('otra-casa', $other->booking_slug);

        $this->put($this->url("/configuracion/motor-reservas/{$other->id}"), ['enabled' => true, 'slug' => 'otra-casa', 'deposit_percent' => 100])->assertSessionHasErrors('enabled');
        $this->put($this->url("/configuracion/motor-reservas/{$other->id}"), ['enabled' => false, 'slug' => 'casa-a', 'deposit_percent' => 100])->assertSessionHasErrors('slug'); // ya usada
        $this->put($this->url("/configuracion/motor-reservas/{$other->id}"), ['enabled' => false, 'slug' => 'Casa A!', 'deposit_percent' => 100])->assertSessionHasErrors('slug');

        // Recepción no configura.
        $recepcion = $this->in(fn () => \App\Models\User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($recepcion)->put($this->url("/configuracion/motor-reservas/{$other->id}"), ['enabled' => false, 'slug' => 'x', 'deposit_percent' => 100])->assertForbidden();
    }

    public function test_css_propio_del_cliente_desde_la_plataforma(): void
    {
        DirectoryTenant::whereKey($this->a['tenant']->id)->update(['booking_css' => ':root{--brand:#123456}</style><script>alert(1)</script>']);
        $this->get($this->url('/booking-casa-a'))->assertInertia(fn ($p) => $p->where('css', ':root{--brand:#123456}<\/style><script>alert(1)</script>'));

        // La plataforma lo cambia y se ve al momento.
        $platform = $this->makePlatform();
        DirectoryTenant::create(['id' => $platform->id, 'slug' => config('billing.issuer.tenant'), 'name' => 'Kaku', 'cell_id' => config('cells.id')]);
        $admin = $this->ctx()->run($platform, fn () => \App\Models\User::create(['name' => 'Admin', 'email' => 'admin@kaku.test', 'password' => 'x', 'role' => 'propietario', 'all_properties' => true]));
        $host = 'http://'.config('billing.issuer.tenant').'.pms.test';
        $this->actingAs($admin)->put("{$host}/plataforma/clientes/{$this->a['tenant']->id}/css", ['booking_css' => 'h1{color:red}'])->assertSessionHas('success');
        $this->actingAs($admin)->get("{$host}/plataforma/clientes/{$this->a['tenant']->id}")->assertInertia(fn ($p) => $p->where('client.booking_css', 'h1{color:red}'));
        auth()->logout();
        $this->get($this->url('/booking-casa-a'))->assertInertia(fn ($p) => $p->where('css', 'h1{color:red}'));
    }

    public function test_el_motor_cobra_con_la_tarifa_del_motor_de_reservas(): void
    {
        $this->in(fn () => \App\Modules\Rates\Models\ChannelTariff::create(['property_id' => $this->a['property']->id, 'channel' => 'web', 'percent' => -10]));
        // Lunes y martes a 100 en la base: en la web, un 10 % menos.
        $this->get($this->url('/booking-casa-a?arrival=2027-03-08&departure=2027-03-10'))
            ->assertInertia(fn ($p) => $p->where('offers.0.total', '180.00')->where('offers.0.nightly', '90.00'));
    }
}
