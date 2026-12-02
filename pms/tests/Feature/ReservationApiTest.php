<?php

namespace Tests\Feature;

use Tests\TestCase;

class ReservationApiTest extends TestCase
{
    private array $a;
    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        $this->h = ['X-Tenant' => 'a', 'Authorization' => 'Bearer '.$this->tokenFor($this->a['user'], $this->a['tenant'])];
    }

    public function test_crea_una_reserva_con_precio_calculado(): void
    {
        // 2027-03-05 es viernes: viernes y sábado +20 %.
        $res = $this->postJson('/api/reservations', [
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => '2027-03-04',
            'departure' => '2027-03-07',
            'holder_name' => 'Andrés Vidal',
        ], $this->h)->assertCreated();

        $this->assertSame('340.00', $res->json('total'));
    }

    public function test_no_permite_solapar_reservas_en_la_misma_unidad(): void
    {
        $this->postJson('/api/reservations', [
            'unit_id' => $this->a['units'][0]->id,
            'arrival' => '2027-03-03',
            'departure' => '2027-03-05',
            'holder_name' => 'Solape',
        ], $this->h)->assertStatus(409);
    }

    public function test_la_salida_de_una_reserva_permite_la_llegada_de_otra_el_mismo_dia(): void
    {
        $this->postJson('/api/reservations', [
            'unit_id' => $this->a['units'][0]->id,
            'arrival' => '2027-03-04',
            'departure' => '2027-03-06',
            'holder_name' => 'Llega cuando el otro sale',
        ], $this->h)->assertCreated();
    }

    public function test_mueve_una_reserva_a_otra_unidad_y_fechas(): void
    {
        $this->patchJson("/api/reservations/{$this->a['reservation']->id}/move", [
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => '2027-03-10',
            'departure' => '2027-03-12',
        ], $this->h)
            ->assertOk()
            ->assertJsonPath('unit_id', $this->a['units'][1]->id)
            ->assertJsonPath('total', '200.00');
    }

    public function test_no_mueve_a_una_unidad_ocupada(): void
    {
        $other = $this->postJson('/api/reservations', [
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => '2027-03-01',
            'departure' => '2027-03-03',
            'holder_name' => 'Ocupa A2',
        ], $this->h)->json('id');

        $this->patchJson("/api/reservations/{$other}/move", [
            'unit_id' => $this->a['units'][0]->id,
            'arrival' => '2027-03-01',
            'departure' => '2027-03-03',
        ], $this->h)->assertStatus(409)->assertJsonFragment(['message' => 'A1 está ocupada por Titular a del 01/03 al 04/03.']);
    }

    public function test_respeta_la_capacidad_de_la_unidad(): void
    {
        $this->postJson('/api/reservations', [
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => '2027-04-01',
            'departure' => '2027-04-02',
            'holder_name' => 'Familia',
            'adults' => 3,
        ], $this->h)->assertStatus(409);
    }
}
