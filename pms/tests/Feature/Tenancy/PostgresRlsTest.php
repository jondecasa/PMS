<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Barrera de base de datos (RLS). Solo corre contra PostgreSQL:
 *   DB_CONNECTION=pgsql DB_DATABASE=pms_test ... php artisan test --filter=PostgresRls
 *
 * El rol de pruebas no debe ser superusuario: los superusuarios se saltan RLS.
 */
class PostgresRlsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS solo existe en PostgreSQL.');
        }
        if (DB::selectOne('select rolsuper or rolbypassrls as bypass from pg_roles where rolname = current_user')->bypass) {
            $this->markTestSkipped('El rol actual se salta RLS; usa un rol de aplicación sin privilegios.');
        }
    }

    public function test_todas_las_tablas_de_cliente_tienen_politica(): void
    {
        $tables = collect(DB::select("select tablename from pg_policies where policyname = 'tenant_isolation'"))->pluck('tablename');

        foreach (['users', 'properties', 'unit_types', 'units', 'reservations', 'guests', 'charges', 'legal_entities', 'property_user', 'invoice_series', 'invoices', 'invoice_lines', 'verifactu_records', 'ticketbai_records', 'payment_accounts', 'guest_payments'] as $t) {
            $this->assertContains($t, $tables, "La tabla {$t} no tiene política RLS");
        }
    }

    public function test_sql_directo_solo_ve_filas_del_cliente_activo(): void
    {
        $a = $this->makeTenantWithData('a');
        $this->makeTenantWithData('b');

        $this->assertSame(0, DB::table('reservations')->count(), 'Sin cliente activo no debe verse ninguna fila');

        $this->ctx()->run($a['tenant'], function () use ($a) {
            $ids = DB::table('reservations')->pluck('id')->all(); // sin Eloquent ni scopes
            $this->assertSame([$a['reservation']->id], $ids);
        });
    }

    public function test_sql_directo_no_puede_escribir_en_otro_cliente(): void
    {
        $a = $this->makeTenantWithData('a');
        $b = $this->makeTenantWithData('b');

        $updated = $this->ctx()->run($a['tenant'], fn () => DB::table('reservations')
            ->where('id', $b['reservation']->id)
            ->update(['holder_name' => 'Hackeado']));

        $this->assertSame(0, $updated);
    }
}
