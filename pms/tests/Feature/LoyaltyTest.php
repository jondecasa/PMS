<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Modules\Customers\Models\Customer;
use App\Modules\Loyalty\Loyalty;
use App\Modules\Loyalty\Models\LoyaltyLevel;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Club de fidelización: niveles a medida, subida automática, nivel a mano y descuento en la web. */
class LoyaltyTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        Mail::fake();
        $this->a = $this->makeTenantWithData('a'); // Doble 100 €, A1 (reservada del 1 al 4 de marzo) y A2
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

    /** Estancia ya terminada de Ana (100 €/noche). */
    private function pastStay(string $arrival, string $departure): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => $arrival, 'departure' => $departure,
            'holder_name' => 'Ana Socia', 'holder_email' => 'ana@example.com', 'status' => Reservation::CHECKED_OUT, 'override_restrictions' => true,
        ]));
    }

    private function setUpClub(): void
    {
        $this->put($this->url('/configuracion/club'), ['enabled' => true, 'name' => 'Club Amigos', 'period_months' => 24, 'show_in_booking' => true, 'description' => null])
            ->assertSessionHasNoErrors();
        $level = fn (array $d) => $this->post($this->url('/configuracion/club/niveles'), $d + ['color' => '#c9a227', 'min_nights' => 0, 'min_spent' => 0, 'match' => 'any', 'benefits' => null])->assertSessionHasNoErrors();
        $level(['name' => 'Plata', 'min_stays' => 2, 'discount_percent' => 5]);
        $level(['name' => 'Oro', 'min_stays' => 4, 'min_spent' => 700, 'discount_percent' => 10, 'benefits' => 'Salida tardía']);
    }

    public function test_los_clientes_suben_de_nivel_segun_las_reglas_del_propietario(): void
    {
        $this->setUpClub();
        $this->pastStay('2027-01-04', '2027-01-06'); // 2 noches, 200 €
        $ana = fn () => $this->in(fn () => Customer::where('email', 'ana@example.com')->sole()->load('loyaltyLevel'));

        // Una estancia: aún no llega a Plata.
        $this->post($this->url('/configuracion/club/recalcular'))->assertSessionHas('success');
        $this->assertNull($ana()->loyalty_level_id);

        // La segunda estancia: al hacer la salida pasa a Plata sola.
        $r = $this->pastStay('2027-01-10', '2027-01-13'); // 3 noches, 300 €
        $this->in(fn () => $r->forceFill(['status' => Reservation::CHECKED_IN])->save());
        $this->in(fn () => $r->forceFill(['status' => Reservation::CHECKED_OUT])->save());
        $this->assertSame('Plata', $ana()->loyaltyLevel->name);

        // Oro con 700 € de gasto (cualquiera de las reglas basta)…
        $this->pastStay('2027-01-20', '2027-01-22');
        $this->in(fn () => app(Loyalty::class)->recalc());
        $this->assertSame('Oro', $ana()->loyaltyLevel->name);

        // …pero si el propietario pide todas (4 estancias y 700 €), baja a Plata.
        $oro = $this->in(fn () => LoyaltyLevel::where('name', 'Oro')->sole());
        $this->put($this->url("/configuracion/club/niveles/{$oro->id}"), ['name' => 'Oro', 'color' => '#c9a227', 'min_stays' => 4, 'min_nights' => 0, 'min_spent' => 700, 'match' => 'all', 'discount_percent' => 10, 'benefits' => 'Salida tardía'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Plata', $ana()->loyaltyLevel->name);

        // Ficha: nivel, cifras del periodo y lo que falta para Oro.
        $id = $ana()->id;
        $this->getJson($this->url("/clientes/{$id}"))->assertOk()
            ->assertJsonPath('loyalty.name', 'Plata')
            ->assertJsonPath('club.stats', ['stays' => 3, 'nights' => 7, 'spent' => '700.00'])
            ->assertJsonPath('club.next.name', 'Oro')
            ->assertJsonPath('club.next.missing.stays', 1);

        // A mano: fijado en Oro no lo mueve el recálculo; fuera del club, tampoco.
        $this->put($this->url("/clientes/{$id}/club"), ['mode' => 'level', 'level_id' => $oro->id])->assertSessionHasNoErrors();
        $this->in(fn () => app(Loyalty::class)->recalc());
        $this->assertSame('Oro', $ana()->loyaltyLevel->name);
        $this->put($this->url("/clientes/{$id}/club"), ['mode' => 'out'])->assertSessionHasNoErrors();
        $this->in(fn () => app(Loyalty::class)->recalc());
        $this->assertNull($ana()->loyalty_level_id);
        $this->put($this->url("/clientes/{$id}/club"), ['mode' => 'auto'])->assertSessionHasNoErrors();
        $this->assertSame('Plata', $ana()->loyaltyLevel->name);

        // Lista de clientes filtrada por nivel; la pestaña cuenta los socios.
        $plata = $this->in(fn () => LoyaltyLevel::where('name', 'Plata')->sole());
        $this->get($this->url("/clientes?nivel={$plata->id}"))->assertInertia(fn (Assert $page) => $page
            ->has('customers', 1)->where('customers.0.loyalty.name', 'Plata')->has('levels', 2));
        $this->get($this->url('/configuracion?tab=club'))->assertInertia(fn (Assert $page) => $page
            ->where('loyalty.levels.0.members', 1)->where('loyalty.levels.1.members', 0));

        // Al borrar un nivel sus socios pasan al que les toque.
        $this->delete($this->url("/configuracion/club/niveles/{$plata->id}"))->assertSessionHasNoErrors();
        $this->assertNull($ana()->loyalty_level_id);
    }

    public function test_los_socios_tienen_su_descuento_en_el_motor_de_reservas(): void
    {
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $entity = $this->a['property']->legal_entity_id;
        $this->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"))->assertSessionHas('success');
        $this->put($this->url("/configuracion/motor-reservas/{$this->a['property']->id}"), ['enabled' => true, 'slug' => 'casa-a', 'deposit_percent' => 100, 'terms' => null])->assertSessionHasNoErrors();
        $this->post($this->url("/configuracion/motor-reservas/{$this->a['property']->id}/promociones"), ['code' => 'INVIERNO', 'percent' => 15, 'active' => true])->assertSessionHasNoErrors();
        $this->setUpClub();
        $this->pastStay('2027-01-04', '2027-01-06');
        $this->pastStay('2027-01-10', '2027-01-12');
        $this->in(fn () => app(Loyalty::class)->recalc());

        auth()->logout();
        $this->get($this->url('/booking-casa-a'))->assertInertia(fn (Assert $page) => $page->where('club.name', 'Club Amigos')->where('club.best', '10'));
        $guest = ['unit_type_id' => $this->a['units'][0]->unit_type_id, 'arrival' => '2027-03-10', 'departure' => '2027-03-12', 'adults' => 2, 'children' => 0, 'holder_name' => 'Ana Socia', 'holder_email' => 'ANA@example.com'];

        // Socia de Plata: −5 % (200 € → 190 €) y la reserva lo recuerda.
        $res = $this->post($this->url('/booking-casa-a'), $guest)->assertSessionHasNoErrors();
        $r = $this->in(fn () => Reservation::where('arrival', '2027-03-10')->sole());
        $this->assertSame(['190.00', 'Plata', null], [(string) $r->total, $r->loyalty_level, $r->promo_code]);
        $this->get($res->headers->get('Location'))->assertInertia(fn (Assert $page) => $page->where('booking.club.level', 'Plata'));

        // Con un código mejor (15 %) gana el código.
        $this->post($this->url('/booking-casa-a'), ['arrival' => '2027-03-14', 'departure' => '2027-03-16', 'promo_code' => 'INVIERNO'] + $guest)->assertSessionHasNoErrors();
        $r = $this->in(fn () => Reservation::where('arrival', '2027-03-14')->sole());
        $this->assertSame(['170.00', null, 'INVIERNO'], [(string) $r->total, $r->loyalty_level, $r->promo_code]);

        // Sin ser socio, sin descuento.
        $this->post($this->url('/booking-casa-a'), ['arrival' => '2027-03-22', 'departure' => '2027-03-24', 'holder_email' => 'otro@example.com', 'holder_name' => 'Otro'] + $guest)->assertSessionHasNoErrors();
        $this->assertSame('200.00', $this->in(fn () => (string) Reservation::where('arrival', '2027-03-22')->sole()->total));
    }

    public function test_con_el_club_apagado_no_hay_niveles(): void
    {
        $this->setUpClub();
        $this->put($this->url('/configuracion/club'), ['enabled' => false, 'name' => 'Club Amigos', 'period_months' => null, 'show_in_booking' => true])->assertSessionHasNoErrors();
        $this->pastStay('2027-01-04', '2027-01-06');
        $this->pastStay('2027-01-10', '2027-01-12');
        $this->assertSame(['up' => 0, 'down' => 0], $this->in(fn () => app(Loyalty::class)->recalc()));
        $this->assertNull($this->in(fn () => app(Loyalty::class)->memberDiscount('ana@example.com', null)));
        $this->get($this->url('/clientes'))->assertInertia(fn (Assert $page) => $page->has('levels', 0));
    }
}
