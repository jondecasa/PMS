<?php

namespace Tests\Feature\Tenancy;

use App\Models\User;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Exceptions\CrossTenantAccess;
use App\Tenancy\Exceptions\TenantContextMissing;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Barrera 1 (Eloquent) y 2 (claves foráneas compuestas) del aislamiento. */
class DataIsolationTest extends TestCase
{
    public function test_sin_cliente_activo_no_se_puede_leer_nada(): void
    {
        $this->makeTenantWithData('a');

        $this->expectException(TenantContextMissing::class);
        Reservation::count();
    }

    public function test_sin_cliente_activo_no_se_puede_crear_nada(): void
    {
        $this->expectException(TenantContextMissing::class);
        User::create(['name' => 'x', 'email' => 'x@x.test', 'password' => 'x']);
    }

    public function test_cada_cliente_solo_ve_sus_datos(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');

        $this->ctx()->run($a['tenant'], function () use ($a, $b) {
            $this->assertSame([$a['reservation']->id], Reservation::pluck('id')->all());
            $this->assertNull(Reservation::find($b['reservation']->id));
            $this->assertSame(1, User::count());
        });
    }

    public function test_no_se_puede_crear_un_registro_para_otro_cliente(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');

        $this->expectException(CrossTenantAccess::class);
        $this->ctx()->run($a['tenant'], fn () => (new User)->forceFill([
            'tenant_id' => $b['tenant']->id, 'name' => 'x', 'email' => 'x@b.test', 'password' => 'x',
        ])->save());
    }

    public function test_no_se_puede_modificar_un_registro_de_otro_cliente_cargado_antes(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');
        $foreign = $this->ctx()->run($b['tenant'], fn () => Reservation::first());

        $this->expectException(CrossTenantAccess::class);
        $this->ctx()->run($a['tenant'], function () use ($foreign) {
            $foreign->holder_name = 'Modificado por A';
            $foreign->save();
        });
    }

    public function test_no_se_puede_borrar_un_registro_de_otro_cliente(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');
        $foreign = $this->ctx()->run($b['tenant'], fn () => Reservation::first());

        $this->expectException(CrossTenantAccess::class);
        $this->ctx()->run($a['tenant'], fn () => $foreign->delete());
    }

    public function test_la_base_de_datos_impide_referencias_cruzadas_aunque_se_salte_eloquent(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');

        // SQL directo: reserva del cliente A apuntando a una unidad del cliente B.
        // Dentro de DB::transaction (punto de guardado) para que PostgreSQL no
        // deje abortada la transacción de la prueba.
        $this->expectException(QueryException::class);
        $this->ctx()->run($a['tenant'], fn () => DB::transaction(fn () => DB::table('reservations')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $a['tenant']->id,
            'property_id' => $a['property']->id,
            'unit_id' => $b['units'][0]->id,
            'code' => 'R-HACK01',
            'arrival' => '2027-05-01',
            'departure' => '2027-05-02',
            'holder_name' => 'Cruce',
        ])));
    }

    public function test_run_restaura_el_cliente_anterior(): void
    {
        $a = $this->makeTenant('a');
        $b = $this->makeTenant('b');

        $this->ctx()->run($a, function () use ($a, $b) {
            $this->ctx()->run($b, fn () => $this->assertSame($b->id, $this->ctx()->id()));
            $this->assertSame($a->id, $this->ctx()->id());
        });
        $this->assertFalse($this->ctx()->check());
    }
}
