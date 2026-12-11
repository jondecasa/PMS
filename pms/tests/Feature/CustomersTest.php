<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Customers\Customers;
use App\Modules\Customers\Models\Customer;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Fichas de cliente: enlace automático, historial, edición, lista negra, buscador y fusión. */
class CustomersTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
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

    private function reserve(array $data, int $unit = 1): Reservation
    {
        return $this->in(fn () => app(CreateReservation::class)->handle($data + ['unit_id' => $this->a['units'][$unit]->id, 'adults' => 2]));
    }

    public function test_cada_reserva_se_enlaza_a_su_cliente_por_email_o_telefono(): void
    {
        $r1 = $this->reserve(['arrival' => '2027-01-10', 'departure' => '2027-01-12', 'holder_name' => 'Ana Gil', 'holder_email' => 'Ana@Example.com', 'holder_phone' => '+34 600 111 222']);
        $r2 = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-04', 'holder_name' => 'Ana G.', 'holder_email' => 'ana@example.com']);
        // Sin email, por teléfono (con otro formato).
        $r3 = $this->reserve(['arrival' => '2027-04-01', 'departure' => '2027-04-02', 'holder_name' => 'A. Gil', 'holder_phone' => '600111222']);
        // Mismo nombre, sin datos de contacto: otra persona.
        $r4 = $this->reserve(['arrival' => '2027-05-01', 'departure' => '2027-05-02', 'holder_name' => 'Ana Gil']);

        $ids = $this->in(fn () => [$r1->fresh()->customer_id, $r2->fresh()->customer_id, $r3->fresh()->customer_id, $r4->fresh()->customer_id]);
        $this->assertSame($ids[0], $ids[1]);
        $this->assertSame($ids[0], $ids[2]);
        $this->assertNotSame($ids[0], $ids[3]);

        $c = $this->in(fn () => Customer::find($ids[0]));
        $this->assertSame(['Ana Gil', 'ana@example.com', '+34 600 111 222', '600111222'], [$c->name, $c->email, $c->phone, $c->phone_key]);

        // Cifras: 3 estancias, 6 noches; una pasada y la próxima.
        $stats = $this->in(fn () => app(Customers::class)->stats([$c->id], null)[$c->id]);
        $this->assertSame([3, 6, '2027-01-10', '2027-03-01'], [$stats['stays'], $stats['nights'], $stats['last_stay'], $stats['next_stay']]);
    }

    public function test_ficha_con_historial_edicion_y_lista_negra(): void
    {
        $r = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Pierre Lefèvre', 'holder_email' => 'pierre@example.com']);
        $id = $this->in(fn () => $r->fresh()->customer_id);

        $this->actingAs($this->a['user'])->get($this->url('/customers'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Customers')->where('customers.0.name', 'Pierre Lefèvre')->where('customers.0.stays', 1));
        $this->getJson($this->url("/customers/{$id}"))->assertOk()->assertJsonPath('reservations.0.code', $r->code)->assertJsonPath('nights', 2);

        $this->put($this->url("/customers/{$id}"), ['name' => 'Pierre Lefèvre', 'email' => 'PIERRE@example.com', 'vip' => true, 'blocked' => true, 'preferences' => 'Almohada firme'])
            ->assertSessionHasErrors('blocked_reason');
        $this->put($this->url("/customers/{$id}"), ['name' => 'Pierre Lefèvre', 'email' => 'PIERRE@example.com', 'phone' => '611 22 33 44', 'vip' => true, 'blocked' => true, 'blocked_reason' => 'Impago', 'preferences' => 'Almohada firme'])
            ->assertSessionHasNoErrors();
        $c = $this->in(fn () => Customer::find($id));
        $this->assertSame(['pierre@example.com', '611223344', true, true, 'Impago'], [$c->email, $c->phone_key, $c->vip, $c->blocked, $c->blocked_reason]);
        $this->assertNotNull($c->blocked_at);

        // La ficha de la reserva lo enseña a recepción.
        $this->getJson($this->url("/reservations/{$r->id}"))->assertJsonPath('customer.blocked', true)->assertJsonPath('customer.preferences', 'Almohada firme');

        // Filtros y buscador.
        $this->get($this->url('/customers?filter=blocked'))->assertInertia(fn ($p) => $p->has('customers', 1));
        $this->get($this->url('/customers?filter=vip&q=pierre'))->assertInertia(fn ($p) => $p->has('customers', 1));
        $this->getJson($this->url('/customers/search?q=6112'))->assertJsonPath('0.name', 'Pierre Lefèvre')->assertJsonPath('0.blocked', true);
        $this->getJson($this->url('/customers/search?q=nadie'))->assertJsonCount(0);

        // Sacarlo de la lista negra borra el motivo.
        $this->put($this->url("/customers/{$id}"), ['name' => 'Pierre Lefèvre', 'vip' => false, 'blocked' => false, 'blocked_reason' => 'x']);
        $this->assertSame([false, null, null], $this->in(fn () => [Customer::find($id)->blocked, Customer::find($id)->blocked_reason, Customer::find($id)->blocked_at]));
    }

    public function test_recepcion_elige_cliente_al_reservar(): void
    {
        $first = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Marta Ruiz', 'holder_email' => 'marta@example.com']);
        $id = $this->in(fn () => $first->fresh()->customer_id);

        // Sin email ni teléfono, pero elegida en el buscador: va a su ficha.
        $this->actingAs($this->a['user'])->post($this->url('/reservations'), [
            'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-03-10', 'departure' => '2027-03-12', 'holder_name' => 'Marta Ruiz',
            'adults' => 2, 'channel' => 'direct', 'customer_id' => $id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->in(fn () => Reservation::where('customer_id', $id)->count()));
    }

    public function test_la_lista_negra_no_puede_reservar_en_la_web(): void
    {
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);
        $entity = $this->a['property']->legal_entity_id;
        $this->actingAs($this->a['user'])->post($this->url("/settings/payments/{$entity}/stripe"));
        $this->get($this->url("/settings/payments/{$entity}/stripe/return"));
        $this->put($this->url("/settings/booking-engine/{$this->a['property']->id}"), ['enabled' => true, 'slug' => 'casa-a', 'deposit_percent' => 100, 'terms' => null]);
        auth()->logout();
        $this->in(fn () => Customer::create(['name' => 'Moroso', 'email' => 'moroso@example.com', 'blocked' => true, 'blocked_reason' => 'Impago']));

        $this->post($this->url('/booking-casa-a'), [
            'unit_type_id' => $this->a['units'][0]->unit_type_id, 'arrival' => '2027-03-10', 'departure' => '2027-03-12',
            'adults' => 2, 'children' => 0, 'holder_name' => 'Otro Nombre', 'holder_email' => 'MOROSO@example.com',
        ])->assertSessionHasErrors('booking');
        $this->assertSame(0, $this->in(fn () => Reservation::where('channel', 'web')->count()));
    }

    public function test_unir_fichas_duplicadas(): void
    {
        $a = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Luis Mora', 'holder_email' => 'luis@example.com']);
        $b = $this->reserve(['arrival' => '2027-04-01', 'departure' => '2027-04-03', 'holder_name' => 'Luis Mora', 'holder_phone' => '699000111']);
        [$keep, $drop] = $this->in(fn () => [$a->fresh()->customer_id, $b->fresh()->customer_id]);
        $this->assertNotSame($keep, $drop);
        $this->in(fn () => Customer::whereKey($drop)->update(['vip' => true, 'notes' => 'Llega tarde']));

        $this->actingAs($this->a['user'])->post($this->url("/customers/{$keep}/merge"), ['other_id' => $drop])->assertSessionHas('success');

        $c = $this->in(fn () => Customer::find($keep));
        $this->assertSame(['luis@example.com', '699000111', true, 'Llega tarde'], [$c->email, $c->phone, $c->vip, $c->notes]);
        $this->assertNull($this->in(fn () => Customer::find($drop)));
        $this->assertSame(2, $this->in(fn () => Reservation::where('customer_id', $keep)->count()));
    }

    public function test_quien_ve_solo_un_alojamiento_solo_ve_sus_clientes_y_limpieza_ninguno(): void
    {
        $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Cliente Visible', 'holder_email' => 'v@example.com']);
        $other = $this->in(fn () => Customer::create(['name' => 'Sin reservas aquí']));

        $limited = $this->in(fn () => User::create(['name' => 'Rec', 'email' => 'rec@a.test', 'password' => 'x', 'role' => 'recepcion', 'all_properties' => false]));
        $this->in(fn () => $limited->properties()->attach($this->a['property']->id, ['tenant_id' => $this->a['tenant']->id]));

        $names = fn () => collect($this->get($this->url('/customers'))->viewData('page')['props']['customers'])->pluck('name')->all();
        $this->actingAs($limited);
        $this->assertContains('Cliente Visible', $names());
        $this->assertNotContains('Sin reservas aquí', $names());
        // El propietario (todos los alojamientos) sí la ve.
        $this->actingAs($this->a['user']);
        $this->assertContains('Sin reservas aquí', $names());
        $this->actingAs($limited);
        $this->getJson($this->url("/customers/{$other->id}"))->assertNotFound();

        $cleaner = $this->in(fn () => User::create(['name' => 'Limp', 'email' => 'l@a.test', 'password' => 'x', 'role' => 'limpieza', 'all_properties' => true]));
        $this->actingAs($cleaner)->get($this->url('/customers'))->assertForbidden();
    }

    public function test_el_comando_enlaza_las_reservas_antiguas(): void
    {
        $r = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Antigua', 'holder_email' => 'antigua@example.com']);
        $this->in(fn () => Reservation::query()->update(['customer_id' => null]));
        $this->in(fn () => Customer::query()->delete());

        $this->artisan('customers:link')->assertSuccessful();

        $this->assertSame('antigua@example.com', $this->in(fn () => $r->fresh()->customer->email));
    }

    private function holder(string $doc, string $type = 'DNI'): array
    {
        return ['first_name' => 'Pierre', 'last_name' => 'Lefèvre', 'document_type' => $type, 'document_number' => $doc, 'nationality' => 'FR', 'birth_date' => '1980-01-01'];
    }

    public function test_el_documento_del_titular_se_ve_junto_al_cliente(): void
    {
        $r = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Pierre Lefèvre', 'holder_email' => 'pierre@example.com']);
        $id = $this->in(fn () => $r->fresh()->customer_id);

        // Al registrar los huéspedes, el documento del primero (el titular) pasa a la ficha, cifrado.
        $this->in(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->storeGuests($r->fresh(), [$this->holder(' x1234567l ', 'NIE'), ['document_number' => '99999999R'] + $this->holder('')]));
        $this->in(function () use ($id) {
            $c = Customer::find($id);
            $this->assertSame(['NIE', 'X1234567L'], [$c->document_type, $c->document_number]);
            $raw = \Illuminate\Support\Facades\DB::table('customers')->where('id', $id)->value('document_number');
            $this->assertStringNotContainsString('X1234567L', $raw);
        });

        $this->actingAs($this->a['user']);
        $this->get($this->url('/customers'))->assertInertia(fn ($p) => $p->where('customers.0.document_number', 'X1234567L')->where('customers.0.document_type', 'NIE'));
        $this->getJson($this->url("/customers/{$id}"))->assertJsonPath('document_number', 'X1234567L');
        $this->getJson($this->url("/reservations/{$r->id}"))->assertJsonPath('customer.document_number', 'X1234567L');
        $this->getJson($this->url('/customers/search?q=Pierre'))->assertJsonPath('0.document_type', 'NIE');

        // Sin número (un menor) no se toca; con otro, se actualiza.
        $this->in(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->storeGuests($r->fresh(), [$this->holder('')]));
        $this->in(fn () => $this->assertSame('X1234567L', Customer::find($id)->document_number));
        $this->in(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->storeGuests($r->fresh(), [$this->holder('48213765K')]));
        $this->in(fn () => $this->assertSame(['DNI', '48213765K'], [Customer::find($id)->document_type, Customer::find($id)->document_number]));

        // Al unir fichas, si la que se queda no tiene documento, toma el de la otra.
        $other = $this->reserve(['arrival' => '2027-04-01', 'departure' => '2027-04-03', 'holder_name' => 'P. Lefèvre', 'holder_email' => 'otro@example.com']);
        $keep = $this->in(fn () => $other->fresh()->customer_id);
        $this->post($this->url("/customers/{$keep}/merge"), ['other_id' => $id])->assertSessionHasNoErrors();
        $this->in(fn () => $this->assertSame('48213765K', Customer::find($keep)->document_number));
    }

    public function test_la_migracion_rellena_el_documento_de_los_clientes(): void
    {
        $r = $this->reserve(['arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Ana Ruiz', 'holder_email' => 'ana@example.com']);
        $id = $this->in(fn () => $r->fresh()->customer_id);
        $this->in(function () use ($r, $id) {
            app(\App\Modules\Reservations\Actions\FrontDesk::class)->storeGuests($r->fresh(), [$this->holder('48213765K')]);
            Customer::whereKey($id)->update(['document_type' => null, 'document_number' => null]);
            $migration = require database_path('migrations/2027_01_06_100000_customer_document.php');
            (fn () => $this->backfill())->call($migration);
            $this->assertSame(['DNI', '48213765K'], [Customer::find($id)->document_type, Customer::find($id)->document_number]);
        });
    }
}
