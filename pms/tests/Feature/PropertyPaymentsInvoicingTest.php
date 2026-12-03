<?php

namespace Tests\Feature;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Verifactu\Chain;
use App\Modules\Payments\GuestPayments;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Properties\Models\Property;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Tests\TestCase;

/** Cuenta de cobro propia y serie de facturas propia por alojamiento. */
class PropertyPaymentsInvoicingTest extends TestCase
{
    private array $a;
    private Property $other;      // segundo alojamiento de la misma sociedad
    private Reservation $rOther;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        \App\Directory\Models\Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        \App\Directory\Models\DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id')]);

        [$this->other, $this->rOther] = $this->as(function () {
            $p = Property::create(['name' => 'Apartamentos', 'type' => 'apartamentos', 'legal_entity_id' => $this->a['property']->legal_entity_id]);
            $u = $p->units()->create(['unit_type_id' => $this->a['units'][0]->unit_type_id, 'name' => 'B1']);

            return [$p, app(CreateReservation::class)->handle(['unit_id' => $u->id, 'arrival' => '2027-03-01', 'departure' => '2027-03-03', 'holder_name' => 'Otro'])];
        });
    }

    private function url(string $path, string $slug = 'a'): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function accountOf(Reservation $r): ?PaymentAccount
    {
        return $this->as(fn () => app(GuestPayments::class)->accountFor($r->fresh()));
    }

    public function test_un_alojamiento_con_cuenta_propia_cobra_en_ella_y_los_demas_en_la_de_la_sociedad(): void
    {
        $this->actingAs($this->a['user']);
        $entity = $this->a['property']->legal_entity_id;

        // Sociedad: Stripe (simulado). Apartamentos: su propio TPV Redsys.
        $this->post($this->url("/configuracion/cobros/{$entity}/stripe"));
        $this->get($this->url("/configuracion/cobros/{$entity}/stripe/vuelta"))->assertSessionHas('success');
        $this->put($this->url("/configuracion/cobros/alojamiento/{$this->other->id}/redsys"), ['use_test' => true])->assertSessionHasNoErrors();

        $this->assertSame('stripe', $this->accountOf($this->a['reservation'])->provider);
        $this->assertSame('redsys', $this->accountOf($this->rOther)->provider);
        $this->assertSame($this->other->id, $this->accountOf($this->rOther)->property_id);

        // Guardar otra vez actualiza su cuenta, no crea otra.
        $this->put($this->url("/configuracion/cobros/alojamiento/{$this->other->id}/redsys"), [
            'merchant_code' => '123456789', 'terminal' => '2', 'environment' => 'test',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->as(fn () => PaymentAccount::count()));
        $this->assertSame('2', $this->accountOf($this->rOther)->redsys_terminal);

        // Quitar la cuenta propia: vuelve a cobrar en la de la sociedad.
        $this->delete($this->url("/configuracion/cobros/alojamiento/{$this->other->id}"))->assertSessionHas('success');
        $this->assertSame('stripe', $this->accountOf($this->rOther)->provider);

        $this->get($this->url('/configuracion'))->assertInertia(fn ($p) => $p
            ->where('payment_accounts.0.properties.1.property.name', 'Apartamentos')
            ->where('payment_accounts.0.properties.1.account.status', 'disabled')
            ->missing('payment_accounts.0.properties.1.account.redsys_secret'));
    }

    public function test_serie_de_facturas_propia_por_alojamiento_con_una_sola_cadena_verifactu(): void
    {
        $this->actingAs($this->a['user']);
        $p = $this->other;
        $this->put($this->url("/configuracion/alojamientos/{$p->id}"), [
            'name' => $p->name, 'type' => $p->type, 'legal_entity_id' => $p->legal_entity_id, 'invoice_prefix' => 'apt',
        ])->assertSessionHasNoErrors();

        $this->post($this->url("/reservas/{$this->rOther->id}/facturar"), ['type' => 'F2'])->assertSessionHasNoErrors();
        $this->post($this->url("/reservas/{$this->a['reservation']->id}/facturar"), ['type' => 'F2'])->assertSessionHasNoErrors();

        $year = now()->year;
        $this->as(function () use ($year) {
            $this->assertSame("APT-S{$year}-000001", Invoice::where('reservation_id', $this->rOther->id)->value('number'));
            $this->assertSame("S{$year}-000001", Invoice::where('reservation_id', $this->a['reservation']->id)->value('number'));
            // Dos series, pero una sola cadena de huellas para la sociedad (NIF).
            $entity = \App\Modules\Properties\Models\LegalEntity::find($this->a['property']->legal_entity_id);
            $this->assertSame([], app(Chain::class)->verify($entity));
            $this->assertSame(2, \App\Modules\Invoicing\Models\VerifactuRecord::whereNotNull('previous_record_id')->count() + 1);
        });
    }

    public function test_el_prefijo_se_valida_y_no_se_repite(): void
    {
        $this->actingAs($this->a['user']);
        $p = $this->other;
        $base = ['name' => $p->name, 'type' => $p->type, 'legal_entity_id' => $p->legal_entity_id];

        $this->put($this->url("/configuracion/alojamientos/{$p->id}"), $base + ['invoice_prefix' => 'A-1'])->assertSessionHasErrors('invoice_prefix');
        $this->put($this->url("/configuracion/alojamientos/{$p->id}"), $base + ['invoice_prefix' => 'APT'])->assertSessionHasNoErrors();
        $q = $this->a['property'];
        $this->put($this->url("/configuracion/alojamientos/{$q->id}"), ['name' => $q->name, 'type' => $q->type ?? 'hotel', 'legal_entity_id' => $q->legal_entity_id, 'invoice_prefix' => 'apt'])
            ->assertSessionHasErrors('invoice_prefix');
    }

    public function test_no_se_configura_la_cuenta_de_un_alojamiento_ajeno(): void
    {
        $b = $this->makeTenantWithData('b');
        $this->actingAs($this->a['user'])->put($this->url("/configuracion/cobros/alojamiento/{$b['property']->id}/redsys"), ['use_test' => true])->assertNotFound();
    }
}
