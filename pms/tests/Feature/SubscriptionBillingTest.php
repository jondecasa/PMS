<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use App\Directory\Services\TenantProvisioner;
use App\Modules\Billing\UsageSnapshot;
use App\Modules\Properties\Models\Property;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Suscripción del PMS: medición de unidades, tarifa respetada por cliente y pantallas. */
class SubscriptionBillingTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Cell::create(['id' => config('cells.id'), 'name' => 'local', 'region' => 'eu', 'base_url' => 'http://x', 'capacity' => 50]);
        $this->a = $this->makeTenantWithData('a'); // 1 alojamiento, 2 unidades
        DirectoryTenant::create(['id' => $this->a['tenant']->id, 'slug' => 'a', 'name' => 'A', 'cell_id' => config('cells.id'), 'price_list' => '2026-12']);
    }

    public function test_un_cliente_nuevo_contrata_con_la_tarifa_vigente(): void
    {
        $t = app(TenantProvisioner::class)->provision('Hotel Nuevo');

        $this->assertSame(\App\Modules\Billing\PriceList::currentVersion(), $t->price_list);
    }

    public function test_la_foto_mensual_es_por_alojamiento_cada_uno_con_su_tarifa(): void
    {
        $this->ctx()->run($this->a['tenant'], function () {
            $p = Property::create(['name' => 'Apartamentos', 'legal_entity_id' => $this->a['property']->legal_entity_id]);
            $t = \App\Modules\Properties\Models\UnitType::create(['name' => 'Apto', 'capacity' => 4, 'base_rate' => 100]);
            foreach (['A1', 'A2', 'A3'] as $n) {
                $p->units()->create(['unit_type_id' => $t->id, 'name' => $n]);
            }
        });
        $b = $this->makeTenantWithData('b'); // otro cliente en la celda: no debe sumarse
        DirectoryTenant::create(['id' => $b['tenant']->id, 'slug' => 'b', 'name' => 'B', 'cell_id' => config('cells.id'), 'price_list' => '2026-12']);

        $this->artisan('billing:snapshot', ['--period' => '2026-12'])->assertSuccessful();
        $this->assertSame(2, UsageSnapshot::where('tenant_id', $b['tenant']->id)->value('billable_units'));

        // Una foto por alojamiento, cada uno con su cuota fija y sus unidades.
        $snaps = UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->orderBy('property_name')->get();
        $this->assertSame([['Alojamiento a', 2, '31.00', '2026-12'], ['Apartamentos', 3, '37.00', '2026-12']], // 19 + 2 × 6 · 19 + 3 × 6
            $snaps->map(fn ($s) => [$s->property_name, $s->billable_units, (string) $s->monthly_amount, $s->price_list])->all());

        // Un alojamiento con tarifa propia se mide con ella; borrado, su foto sin cobrar desaparece.
        app(\App\Modules\Billing\PriceLists::class)->create([
            'version' => '2027-01', 'name' => 'Especial', 'base_fee' => '10.00', 'floor_per_unit' => '4.00',
            'tiers' => [[null, '5.00']], 'annual_discount' => '0.10', 'vat_rate' => '21.00',
        ]);
        $this->ctx()->run($this->a['tenant'], fn () => Property::where('name', 'Apartamentos')->update(['price_list' => '2027-01']));
        $this->artisan('billing:snapshot', ['--period' => '2026-12'])->assertSuccessful();
        $this->assertSame('25.00', (string) UsageSnapshot::where('property_name', 'Apartamentos')->value('monthly_amount')); // 10 + 3 × 5

        $this->ctx()->run($this->a['tenant'], function () {
            $p = Property::where('name', 'Apartamentos')->first();
            $p->units()->delete();
            $p->delete();
        });
        $this->artisan('billing:snapshot', ['--period' => '2026-12'])->assertSuccessful();
        $this->assertSame(['Alojamiento a'], UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->pluck('property_name')->all());
    }

    public function test_un_cliente_sin_registro_en_el_directorio_no_bloquea_a_los_demas(): void
    {
        $this->makeTenantWithData('huerfano'); // existe en la celda pero no en el directorio

        $this->artisan('billing:snapshot', ['--period' => '2026-12'])
            ->expectsOutputToContain('Sin medir (revisar su registro en el directorio): huerfano')
            ->assertFailed();
        $this->assertSame(1, UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->count());
    }

    public function test_repetir_la_foto_del_mismo_mes_la_actualiza(): void
    {
        $this->artisan('billing:snapshot', ['--period' => '2026-12']);
        $this->ctx()->run($this->a['tenant'], fn () => $this->a['property']->units()->create(['unit_type_id' => $this->a['units'][0]->unit_type_id, 'name' => 'A3']));
        $this->artisan('billing:snapshot', ['--period' => '2026-12']);

        $this->assertSame(1, UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->count());
        $this->assertSame(3, UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->value('billable_units'));
    }

    public function test_un_cliente_conserva_su_tarifa_aunque_suban_los_precios(): void
    {
        $lists = app(\App\Modules\Billing\PriceLists::class);
        $lists->create([
            'version' => '2027-06', 'name' => 'Tarifa junio 2027', 'base_fee' => '25.00', 'floor_per_unit' => '4.50',
            'tiers' => [[10, '7.00'], [null, '4.50']], 'annual_discount' => '0.10', 'vat_rate' => '21.00',
        ]);
        $lists->makeCurrent('2027-06');

        $this->artisan('billing:snapshot', ['--period' => '2027-07']);
        $this->assertSame('31.00', UsageSnapshot::where('tenant_id', $this->a['tenant']->id)->value('monthly_amount')); // sigue con 19 + 2 × 6

        $new = app(TenantProvisioner::class)->provision('Cliente de 2027');
        $this->assertSame('2027-06', $new->price_list);
    }

    public function test_el_propietario_ve_su_suscripcion(): void
    {
        $this->actingAs($this->a['user'])->get('http://a.pms.test/configuracion')
            ->assertInertia(fn (Assert $p) => $p
                ->where('subscription.units', 2)
                ->where('subscription.monthly', '31.00')
                ->where('subscription.by_property.0.name', 'Alojamiento a')
                ->where('subscription.by_property.0.quote.monthly', '31.00')
                ->where('subscription.by_property.0.quote.base_fee', '19.00')     // claves que lee la interfaz
                ->where('subscription.by_property.0.quote.per_unit', '15.50')
                ->where('subscription.price_list.floor_per_unit', '4.00')
                ->where('subscription.newer_price_list.version', \App\Modules\Billing\PriceList::currentVersion())); // contrató con 2026-12: se le avisa de la nueva sin cambiarle el precio
    }

    public function test_la_pagina_publica_de_precios_usa_la_tarifa_vigente(): void
    {
        $this->get('http://pms.test/precios')->assertRedirect('/#precios'); // la antigua página lleva a la sección de la portada
        $this->get('http://pms.test/')
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Central/Landing')
                ->where('price_list.version', \App\Modules\Billing\PriceList::currentVersion())
                ->where('examples.0.units', 5)
                ->where('examples.0.monthly', '135.90')); // 99 + 7,50 + 7,44 + 7,38 + 7,32 + 7,26 (5 habitaciones)
    }
}
