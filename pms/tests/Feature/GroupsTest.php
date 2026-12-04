<?php

namespace Tests\Feature;

use App\Modules\Customers\Customers;
use App\Modules\Groups\Models\ReservationGroup;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Reservas de grupo: alta todo o nada, rooming list, cobro repartido, factura única y cancelación. */
class GroupsTest extends TestCase
{
    private array $a;
    private array $units;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-20 12:00:00');
        $this->a = $this->makeTenantWithData('a');
        // A1 y A2 del fixture (A1 ocupada del 1 al 4 de marzo) y dos más.
        $this->units = $this->in(fn () => [
            ...$this->a['units'],
            $this->a['property']->units()->create(['unit_type_id' => $this->a['units'][0]->unit_type_id, 'name' => 'A3', 'sort' => 2]),
            $this->a['property']->units()->create(['unit_type_id' => $this->a['units'][0]->unit_type_id, 'name' => 'A4', 'sort' => 3]),
        ]);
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

    /** Grupo de lunes a miércoles (sin recargo de fin de semana): 200 € por habitación. */
    private function payload(array $over = []): array
    {
        return $over + [
            'property_id' => $this->a['property']->id, 'name' => 'Boda García', 'arrival' => '2027-03-08', 'departure' => '2027-03-10',
            'contact_name' => 'Laura García', 'contact_email' => 'laura@example.com', 'channel' => 'direct',
            'rooms' => [
                ['unit_id' => $this->units[1]->id, 'adults' => 2, 'guest_name' => 'Pedro Gil'],
                ['unit_id' => $this->units[2]->id, 'adults' => 2],
                ['unit_id' => $this->units[3]->id, 'adults' => 1],
            ],
        ];
    }

    private function group(): ReservationGroup
    {
        $this->post($this->url('/grupos'), $this->payload())->assertSessionHasNoErrors()->assertRedirect();

        return $this->in(fn () => ReservationGroup::firstOrFail());
    }

    public function test_alta_de_grupo_con_sus_habitaciones_y_quien_paga(): void
    {
        // Disponibles: A1 está ocupada del 1 al 4 de marzo.
        $this->getJson($this->url("/grupos/disponibles?property_id={$this->a['property']->id}&arrival=2027-03-02&departure=2027-03-04"))
            ->assertJsonCount(3)->assertJsonPath('0.name', 'A2')->assertJsonPath('0.total', '200.00');

        $g = $this->group();
        $rooms = $this->in(fn () => Reservation::where('group_id', $g->id)->with('unit')->get()->sortBy('unit.sort')->values());
        $this->assertSame(['A2', 'A3', 'A4'], $rooms->pluck('unit.name')->all());
        $this->assertSame(['Pedro Gil', 'Boda García · 2/3', 'Boda García · 3/3'], $rooms->pluck('holder_name')->all());
        $this->assertSame(['200.00', '200.00', '200.00'], $rooms->map(fn ($r) => (string) $r->total)->all());
        $this->assertTrue($rooms->every(fn ($r) => $r->customer_id === $g->customer_id));
        $this->assertSame('laura@example.com', $this->in(fn () => $g->customer->email));
        // Para la ficha de quien paga, el grupo cuenta como una estancia.
        $this->assertSame(1, $this->in(fn () => app(Customers::class)->stats([$g->customer_id], null)[$g->customer_id]['stays']));

        $this->get($this->url("/grupos/{$g->id}"))->assertOk()->assertInertia(fn ($p) => $p->component('Group')
            ->has('rooms', 3)->where('summary.total', '600.00')->where('summary.pending', '600.00')->where('group.nights', 2));
        $this->get($this->url('/grupos'))->assertInertia(fn ($p) => $p->component('Groups')->where('groups.0.rooms', 3));
        $this->getJson($this->url("/reservas/{$rooms[0]->id}"))->assertJsonPath('group.name', 'Boda García')->assertJsonPath('group.rooms', 3);
    }

    public function test_si_una_habitacion_no_esta_libre_no_se_crea_nada(): void
    {
        $this->post($this->url('/grupos'), $this->payload(['arrival' => '2027-03-02', 'departure' => '2027-03-04', 'rooms' => [
            ['unit_id' => $this->units[0]->id, 'adults' => 2], // ocupada
            ['unit_id' => $this->units[1]->id, 'adults' => 2],
        ]]))->assertSessionHas('error');

        $this->assertSame([0, 0], $this->in(fn () => [ReservationGroup::count(), Reservation::whereNotNull('group_id')->count()]));
        // Una sola habitación no es un grupo; la misma unidad dos veces tampoco.
        $this->post($this->url('/grupos'), $this->payload(['rooms' => [['unit_id' => $this->units[1]->id, 'adults' => 2]]]))->assertSessionHasErrors('rooms');
        $this->post($this->url('/grupos'), $this->payload(['rooms' => [['unit_id' => $this->units[1]->id, 'adults' => 2], ['unit_id' => $this->units[1]->id, 'adults' => 2]]]))
            ->assertSessionHasErrors('rooms.0.unit_id');
    }

    public function test_rooming_list_y_csv(): void
    {
        $g = $this->group();
        $ids = $this->in(fn () => Reservation::where('group_id', $g->id)->orderBy('holder_name')->pluck('id')->all());

        $this->put($this->url("/grupos/{$g->id}/rooming"), ['names' => [$ids[0] => 'Ana Ruiz', $ids[1] => '  ']])->assertSessionHas('success');
        $this->assertSame('Ana Ruiz', $this->in(fn () => Reservation::find($ids[0])->holder_name));
        $this->assertNotSame('', $this->in(fn () => Reservation::find($ids[1])->holder_name));

        $csv = $this->get($this->url("/grupos/{$g->id}/rooming.csv"))->assertOk()->streamedContent();
        $this->assertStringContainsString('Unidad;Tipología;Huésped', $csv);
        $this->assertStringContainsString('Ana Ruiz', $csv);
        $this->assertSame(4, substr_count(trim($csv), "\n") + 1);
    }

    public function test_el_cobro_al_grupo_se_reparte_entre_las_habitaciones(): void
    {
        $g = $this->group();

        $this->post($this->url("/grupos/{$g->id}/cobro"), ['amount' => '350', 'method' => 'transfer'])->assertSessionHas('success');
        $paid = $this->in(fn () => Reservation::where('group_id', $g->id)->with('unit')->get()->sortBy('unit.sort')->map(fn ($r) => (string) $r->paid)->values()->all());
        $this->assertSame(['200.00', '150.00', '0.00'], $paid);
        $this->assertSame(2, $this->in(fn () => Payment::where('method', 'transfer')->count()));

        // Lo que sobra va a la primera habitación.
        $this->post($this->url("/grupos/{$g->id}/cobro"), ['amount' => '260', 'method' => 'cash']);
        $this->get($this->url("/grupos/{$g->id}"))->assertInertia(fn ($p) => $p->where('summary.paid', '610.00')->where('summary.pending', '-10.00'));
    }

    public function test_una_factura_para_todo_el_grupo(): void
    {
        $g = $this->group();
        $ids = $this->in(fn () => Reservation::where('group_id', $g->id)->pluck('id'));

        $this->post($this->url("/grupos/{$g->id}/facturar"), ['type' => 'F1', 'customer_name' => 'Laura García'])->assertSessionHas('error');
        $this->post($this->url("/grupos/{$g->id}/facturar"), ['type' => 'F2'])->assertSessionHas('success');

        $invoice = $this->in(fn () => Invoice::with('lines')->firstOrFail());
        $this->assertSame(['600.00', 3], [(string) $invoice->total, $invoice->lines->count()]);
        $this->assertStringContainsString('Boda García', $invoice->description);
        $this->assertSame([$invoice->id], $this->in(fn () => Reservation::whereIn('id', $ids)->pluck('invoice_id')->unique()->values()->all()));

        // Facturado: la ficha de cada habitación queda cerrada y no se puede volver a facturar.
        $this->post($this->url("/reservas/{$ids[0]}/cargos"), ['category' => 'otros', 'concept' => 'X', 'quantity' => 1, 'unit_price' => 5])->assertSessionHas('error');
        $this->post($this->url("/grupos/{$g->id}/facturar"), ['type' => 'F2'])->assertSessionHas('error');

        // La rectificativa libera todas las habitaciones.
        $this->post($this->url("/facturas/{$invoice->id}/rectificar"), ['reason' => 'Cambio de titular'])->assertRedirect();
        $this->assertSame(0, $this->in(fn () => Reservation::whereIn('id', $ids)->whereNotNull('invoice_id')->count()));
    }

    public function test_anadir_habitacion_y_cancelar_el_grupo(): void
    {
        $g = $this->group();
        $this->in(fn () => $this->a['property']->units()->create(['unit_type_id' => $this->a['units'][0]->unit_type_id, 'name' => 'A5', 'sort' => 4]));
        $a5 = $this->in(fn () => \App\Modules\Properties\Models\Unit::where('name', 'A5')->value('id'));

        $this->post($this->url("/grupos/{$g->id}/habitaciones"), ['unit_id' => $a5, 'adults' => 2, 'guest_name' => 'Tardío'])->assertSessionHas('success');
        $added = $this->in(fn () => Reservation::where('unit_id', $a5)->firstOrFail());
        $this->assertSame([$g->id, '2027-03-08', 'Tardío'], [$added->group_id, $added->arrival->toDateString(), $added->holder_name]);

        // Una ya en casa no se cancela con el grupo.
        $this->in(fn () => $added->forceFill(['status' => Reservation::CHECKED_IN])->save());
        $this->post($this->url("/grupos/{$g->id}/cancelar"))->assertSessionHas('success');
        $this->assertSame([3, 1], $this->in(fn () => [
            Reservation::where('group_id', $g->id)->where('status', Reservation::CANCELLED)->count(),
            Reservation::where('group_id', $g->id)->where('status', Reservation::CHECKED_IN)->count(),
        ]));
    }

    public function test_otro_cliente_no_ve_el_grupo(): void
    {
        $g = $this->group();
        $b = $this->makeTenantWithData('b');

        $this->actingAs($b['user'])->get("http://b.pms.test/grupos/{$g->id}")->assertNotFound();
        $this->post("http://b.pms.test/grupos/{$g->id}/cancelar")->assertNotFound();
    }
}
