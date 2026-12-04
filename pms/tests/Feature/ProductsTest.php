<?php

namespace Tests\Feature;

use App\Directory\Models\DirectoryTenant;
use App\Modules\BookingEngine\BookingConfirmedMail;
use App\Modules\Payments\Models\GuestPayment;
use App\Modules\Products\Models\Product;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Catálogo de productos: configuración, cargo rápido en la ficha y extras en el motor de reservas. */
class ProductsTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        Mail::fake();
        $this->a = $this->makeTenantWithData('a');
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    private function in(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function product(array $over = []): array
    {
        return $over + ['name' => 'Desayuno', 'description' => 'Buffet', 'category' => 'restauracion', 'price' => '9,50', 'pricing' => 'person_night', 'active' => true, 'online' => true];
    }

    private function create(array $over = []): Product
    {
        $this->actingAs($this->a['user'])->post($this->url("/configuracion/productos/{$this->a['property']->id}"), $this->product($over))->assertSessionHasNoErrors();

        return $this->in(fn () => Product::latest('sort')->firstOrFail());
    }

    public function test_el_catalogo_se_configura_por_alojamiento(): void
    {
        // El precio admite coma decimal en el formulario: se normaliza en el cliente; aquí, con punto.
        $p = $this->create(['price' => '9.50']);
        $this->assertSame(['Desayuno', '9.50', 'person_night', true, 0], [$p->name, (string) $p->price, $p->pricing, $p->online, $p->sort]);
        $this->assertSame(10, $p->vatRate());

        $parking = $this->create(['name' => 'Parking', 'category' => 'parking', 'price' => '12', 'pricing' => 'night', 'online' => false]);
        $this->assertSame(1, $parking->sort);

        $this->get($this->url('/configuracion'))->assertInertia(fn ($pg) => $pg
            ->where('products.properties.0.products.0.name', 'Desayuno')
            ->where('products.properties.0.products.1.vat_rate', 21));

        // Orden, edición, validación y borrado.
        $this->patch($this->url("/configuracion/productos/{$parking->id}/orden"), ['direction' => 'up']);
        $this->assertSame(['Parking', 'Desayuno'], $this->in(fn () => Product::orderBy('sort')->pluck('name')->all()));
        $this->put($this->url("/configuracion/productos/{$p->id}"), $this->product(['price' => '11', 'active' => false]))->assertSessionHasNoErrors();
        $this->assertSame(['11.00', false], $this->in(fn () => [(string) $p->fresh()->price, $p->fresh()->active]));
        $this->post($this->url("/configuracion/productos/{$this->a['property']->id}"), $this->product(['price' => '0', 'pricing' => 'mes', 'category' => 'x']))
            ->assertSessionHasErrors(['price', 'pricing', 'category']);
        $this->delete($this->url("/configuracion/productos/{$p->id}"))->assertSessionHas('success');
        $this->assertSame(1, $this->in(fn () => Product::count()));
    }

    public function test_solo_el_propietario_configura_y_cada_cliente_ve_lo_suyo(): void
    {
        $p = $this->create();
        $b = $this->makeTenantWithData('b');

        $this->actingAs($b['user'])->put($this->url("/configuracion/productos/{$p->id}", 'b'), $this->product(['name' => 'Hackeado']))->assertNotFound();
        $this->assertSame('Desayuno', $this->in(fn () => $p->fresh()->name));
    }

    public function test_un_clic_en_la_ficha_carga_el_producto_con_la_cantidad_de_la_estancia(): void
    {
        $p = $this->create(['price' => '9.50']); // por persona y noche
        $r = $this->in(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-02-20', 'departure' => '2027-02-23', 'holder_name' => 'Ana', 'adults' => 2,
        ]));

        $this->get($this->url("/reservas/{$r->id}"))->assertJsonPath('products.0.name', 'Desayuno')->assertJsonPath('products.0.quantity', 6);

        $this->post($this->url("/reservas/{$r->id}/productos"), ['product_id' => $p->id])->assertSessionHas('success');
        $c = $this->in(fn () => Charge::firstOrFail());
        $this->assertSame(['Desayuno', '6.00', '9.50', '57.00', '10.00', $p->id], [$c->concept, (string) $c->quantity, (string) $c->unit_price, (string) $c->amount, (string) $c->vat_rate, $c->product_id]);
        $this->assertSame('57.00', $this->in(fn () => (string) $r->fresh()->extras));

        // Cantidad indicada a mano; un producto desactivado ya no se puede cargar.
        $this->post($this->url("/reservas/{$r->id}/productos"), ['product_id' => $p->id, 'quantity' => 1]);
        $this->assertSame('66.50', $this->in(fn () => (string) $r->fresh()->extras));
        $this->in(fn () => $p->forceFill(['active' => false])->save());
        $this->post($this->url("/reservas/{$r->id}/productos"), ['product_id' => $p->id])->assertSessionHasErrors('product_id');

        // Cambiar el catálogo no toca lo ya cargado.
        $this->in(fn () => $p->forceFill(['price' => '20', 'name' => 'Otro'])->save());
        $this->assertSame(['Desayuno', '57.00'], $this->in(fn () => [Charge::first()->concept, (string) Charge::first()->amount]));
    }

    public function test_el_huesped_anade_extras_al_reservar_y_se_suman_al_pago(): void
    {
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"));
        $this->put($this->url("/configuracion/motor-reservas/{$this->a['property']->id}"), ['enabled' => true, 'slug' => 'casa-a', 'deposit_percent' => 50, 'terms' => null])->assertSessionHasNoErrors();

        $breakfast = $this->create(['price' => '9.50']);                                                   // 2 pax × 2 noches = 38,00
        $crib = $this->create(['name' => 'Cuna', 'category' => 'otros', 'price' => '10', 'pricing' => 'unit']); // 10,00
        $dinner = $this->create(['name' => 'Cena', 'price' => '22', 'pricing' => 'unit', 'online' => false]);  // no se vende en la web
        auth()->logout();

        $this->get($this->url('/booking-casa-a?arrival=2027-03-01&departure=2027-03-03&adults=2'))
            ->assertInertia(fn ($pg) => $pg->has('extras', 2)->where('extras.0.name', 'Desayuno')->where('extras.1.pricing', 'unit'));

        $res = $this->post($this->url('/booking-casa-a'), [
            'unit_type_id' => $this->a['units'][0]->unit_type_id, 'arrival' => '2027-03-01', 'departure' => '2027-03-03',
            'adults' => 2, 'children' => 0, 'holder_name' => 'Ana Web', 'holder_email' => 'ana@example.com',
            'extras' => [$breakfast->id, $crib->id, $dinner->id],
        ]);
        $res->assertRedirect();

        $r = $this->in(fn () => Reservation::where('channel', 'web')->firstOrFail());
        $this->assertSame(['200.00', '48.00'], [(string) $r->total, (string) $r->extras]);
        $this->assertSame(['Cuna', 'Desayuno'], $this->in(fn () => Charge::orderBy('concept')->pluck('concept')->all()));
        // Paga el 50 % de estancia + extras.
        $this->assertSame('124.00', $this->in(fn () => (string) GuestPayment::firstOrFail()->amount));

        $this->post($this->url('/pago/'.substr($res->headers->get('Location'), -48).'/simulado'), ['result' => 'ok']);
        $text = $this->in(fn () => (new BookingConfirmedMail($r->fresh(['property', 'unit.unitType'])))->render());
        $this->assertStringContainsString('Desayuno × 4', $text);
        $this->assertStringContainsString('248', $text);
        $this->assertStringContainsString('124', $text);
    }
}
