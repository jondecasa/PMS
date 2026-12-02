<?php

namespace Tests\Feature;

use App\Directory\Models\Cell;
use App\Directory\Services\TenantProvisioner;
use App\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CellDirectoryTest extends TestCase
{
    private function cell(string $id, int $capacity, array $extra = []): Cell
    {
        return Cell::create(['id' => $id, 'name' => $id, 'region' => 'eu-west', 'base_url' => "https://{$id}.pms.example", 'capacity' => $capacity] + $extra);
    }

    public function test_el_alta_crea_el_cliente_en_el_directorio_y_en_la_celda_local(): void
    {
        $this->cell(config('cells.id'), 10);

        $entry = app(TenantProvisioner::class)->provision('Casa Rural El Olivar');

        $this->assertSame('casa-rural-el-olivar', $entry->slug);
        $this->assertSame(config('cells.id'), $entry->cell_id);
        $local = Tenant::find($entry->id);
        $this->assertNotNull($local);
        $this->assertNotNull($local->wrapped_key);
    }

    public function test_se_elige_la_celda_con_mas_hueco_y_las_dedicadas_no_reciben_clientes(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Creado.'], 201)]);
        $this->cell('cell-a', 5);
        $this->cell('cell-b', 50);
        $this->cell('cell-vip', 500, ['dedicated' => true]);

        $entry = app(TenantProvisioner::class)->provision('Hostal Brisa');

        $this->assertSame('cell-b', $entry->cell_id);
        Http::assertSent(fn ($req) => $req->url() === 'https://cell-b.pms.example/internal/tenants');
    }

    public function test_una_celda_se_marca_llena_al_alcanzar_su_capacidad(): void
    {
        $this->cell(config('cells.id'), 2);
        $p = app(TenantProvisioner::class);

        $p->provision('Uno');
        $p->provision('Dos');

        $this->assertSame(Cell::FULL, Cell::find(config('cells.id'))->status);
        $this->expectException(RuntimeException::class);
        $p->provision('Tres');
    }

    public function test_el_directorio_indica_la_celda_de_un_cliente(): void
    {
        $this->cell(config('cells.id'), 10);
        app(TenantProvisioner::class)->provision('Casa Olivar', 'olivar');

        $this->getJson('/directory/resolve/olivar')
            ->assertOk()
            ->assertJsonPath('cell_url', 'https://'.config('cells.id').'.pms.example');
        $this->getJson('/directory/resolve/no-existe')->assertNotFound();
    }

    public function test_la_api_interna_exige_token(): void
    {
        config(['services.cells.internal_token' => 'secreto']);
        $payload = ['id' => '0f0c1f4e-7a0e-4a77-9a32-2a1b8f0a1c11', 'slug' => 'nuevo', 'name' => 'Nuevo'];

        $this->postJson('/internal/tenants', $payload)->assertUnauthorized();
        $this->withToken('secreto')->postJson('/internal/tenants', $payload)->assertCreated();
        $this->withToken('secreto')->postJson('/internal/tenants', $payload)->assertOk(); // idempotente
    }
}
