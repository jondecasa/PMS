<?php

namespace App\Tenancy\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Seguridad a nivel de fila en PostgreSQL. Segunda barrera, independiente
 * del código: aunque falte un filtro o se escriba SQL a mano, la base de
 * datos no devuelve ni acepta filas de otro cliente.
 *
 * Requisitos en producción:
 *  - La aplicación conecta con un rol que NO es superusuario ni tiene BYPASSRLS.
 *  - FORCE hace que la política se aplique también al propietario de la tabla.
 *  - Las migraciones y tareas de plataforma usan un rol aparte con BYPASSRLS.
 */
class Rls
{
    public static function enable(string $table): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $setting = config('tenancy.pg_setting');
        $expr = "tenant_id = NULLIF(current_setting('{$setting}', true), '')::uuid";

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("CREATE POLICY tenant_isolation ON {$table} USING ({$expr}) WITH CHECK ({$expr})");
    }

    public static function disable(string $table): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
        DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
    }

    /** Columna tenant_id estándar: UUID, obligatoria, indexada y con clave foránea. */
    public static function column(Blueprint $table): void
    {
        $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
    }
}
