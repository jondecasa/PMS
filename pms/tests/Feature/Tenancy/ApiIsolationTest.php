<?php

namespace Tests\Feature\Tenancy;

use App\Directory\Models\Cell;
use App\Directory\Models\DirectoryTenant;
use Tests\TestCase;

/** El aislamiento visto desde fuera: peticiones HTTP a la API. */
class ApiIsolationTest extends TestCase
{
    public function test_sin_cliente_identificado_la_api_responde_400(): void
    {
        $this->getJson('/api/me')->assertStatus(400);
    }

    public function test_cliente_inexistente_responde_404(): void
    {
        $this->getJson('/api/me', ['X-Tenant' => 'no-existe'])->assertNotFound();
    }

    public function test_el_cliente_se_identifica_por_subdominio(): void
    {
        $a = $this->makeTenantWithData('olivar');
        $token = $this->tokenFor($a['user'], $a['tenant']);

        $this->withToken($token)->getJson('http://olivar.pms.test/api/me')
            ->assertOk()
            ->assertJsonPath('email', 'recepcion@olivar.test');
    }

    public function test_login_con_credenciales_de_otro_cliente_falla(): void
    {
        $this->makeTenantWithData('a');
        $this->makeTenantWithData('b');

        $this->postJson('/api/auth/token', ['email' => 'recepcion@a.test', 'password' => 'secret-pass'], ['X-Tenant' => 'b'])
            ->assertStatus(422);
        $this->postJson('/api/auth/token', ['email' => 'recepcion@a.test', 'password' => 'secret-pass'], ['X-Tenant' => 'a'])
            ->assertOk()->assertJsonStructure(['token']);
    }

    public function test_el_token_de_un_cliente_no_vale_en_otro(): void
    {
        $a = $this->makeTenantWithData('a');
        $this->makeTenantWithData('b');
        $token = $this->tokenFor($a['user'], $a['tenant']);

        $this->withToken($token)->getJson('/api/me', ['X-Tenant' => 'b'])->assertUnauthorized();
    }

    public function test_no_se_puede_leer_una_reserva_de_otro_cliente_por_su_id(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');
        $token = $this->tokenFor($a['user'], $a['tenant']);

        $this->withToken($token)->getJson('/api/reservations/'.$b['reservation']->id, ['X-Tenant' => 'a'])->assertNotFound();
        $this->withToken($token)->getJson('/api/reservations/'.$a['reservation']->id, ['X-Tenant' => 'a'])->assertOk();
    }

    public function test_no_se_puede_reservar_en_una_unidad_de_otro_cliente(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');
        $token = $this->tokenFor($a['user'], $a['tenant']);

        $this->withToken($token)->postJson('/api/reservations', [
            'unit_id' => $b['units'][1]->id,
            'arrival' => '2027-06-01',
            'departure' => '2027-06-03',
            'holder_name' => 'Intento cruzado',
        ], ['X-Tenant' => 'a'])->assertNotFound();
    }

    public function test_el_planning_solo_devuelve_datos_del_cliente(): void
    {
        $a = $this->makeTenantWithData('a');
        $this->makeTenantWithData('b');
        $token = $this->tokenFor($a['user'], $a['tenant']);

        $res = $this->withToken($token)->getJson('/api/planning?from=2027-02-25&days=14', ['X-Tenant' => 'a'])->assertOk();

        $this->assertSame([$a['reservation']->id], array_column($res->json('reservations'), 'id'));
        $this->assertCount(2, $res->json('units'));
    }

    public function test_cliente_de_otra_celda_recibe_421_con_la_url_de_su_celda(): void
    {
        Cell::create(['id' => 'cell-eu-2', 'name' => 'eu-2', 'region' => 'eu-west', 'base_url' => 'https://cell-eu-2.pms.example', 'capacity' => 10]);
        DirectoryTenant::create(['slug' => 'lejano', 'name' => 'Lejano', 'cell_id' => 'cell-eu-2']);

        $this->getJson('/api/me', ['X-Tenant' => 'lejano'])
            ->assertStatus(421)
            ->assertJsonPath('cell_url', 'https://cell-eu-2.pms.example');
    }
}
