<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - Tipologías comunes a toda la cuenta (catálogo reutilizable entre
 *   alojamientos), en vez de una lista por alojamiento.
 * - Unidades: precio propio opcional (si no, el de su tipología) y modo
 *   mantenimiento (no admite reservas nuevas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->decimal('base_rate', 10, 2)->nullable();          // null = precio de la tipología
            $table->boolean('maintenance')->default(false);
            $table->string('maintenance_reason', 200)->nullable();
            $table->timestamp('maintenance_since')->nullable();
        });
        Schema::table('unit_types', function (Blueprint $table) {
            $table->string('description', 300)->nullable();
        });

        // Fusiona las tipologías con el mismo nombre en distintos alojamientos.
        // Si el precio difiere, la unidad conserva el suyo como precio propio.
        Rls::forEachTenant(function (string $tenantId) {
            $types = DB::table('unit_types')->where('tenant_id', $tenantId)->orderBy('created_at')->orderBy('id')->get();
            $keepers = [];
            foreach ($types as $t) {
                $key = mb_strtolower(trim($t->name));
                $keeper = $keepers[$key] ?? null;
                if (! $keeper) {
                    $keepers[$key] = $t;
                    continue;
                }
                if ((int) $keeper->capacity !== (int) $t->capacity) {
                    // Mismo nombre, distinta capacidad: son tipologías distintas.
                    $name = "{$t->name} ({$t->capacity} pax)";
                    DB::table('unit_types')->where('id', $t->id)->update(['name' => $name]);
                    $keepers[mb_strtolower($name)] = $t;
                    continue;
                }
                $units = DB::table('units')->where('tenant_id', $tenantId)->where('unit_type_id', $t->id);
                if (bccomp((string) $keeper->base_rate, (string) $t->base_rate, 2) !== 0) {
                    (clone $units)->whereNull('base_rate')->update(['base_rate' => $t->base_rate]);
                }
                $units->update(['unit_type_id' => $keeper->id]);
                DB::table('unit_types')->where('id', $t->id)->delete();
            }
        });

        Schema::table('unit_types', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'property_id']);
        });
        Schema::table('unit_types', function (Blueprint $table) {
            $table->dropColumn('property_id');
            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('unit_types', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'name']);
            $table->uuid('property_id')->nullable();
            $table->dropColumn('description');
        });
        // Vuelve a asignar cada tipología al alojamiento de su primera unidad.
        Rls::forEachTenant(function (string $tenantId) {
            foreach (DB::table('unit_types')->where('tenant_id', $tenantId)->get() as $t) {
                $pid = DB::table('units')->where('tenant_id', $tenantId)->where('unit_type_id', $t->id)->value('property_id');
                DB::table('unit_types')->where('id', $t->id)->update(['property_id' => $pid]);
            }
        });
        Schema::table('unit_types', function (Blueprint $table) {
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Schema::table('units', function (Blueprint $table) {
            $table->dropColumn(['base_rate', 'maintenance', 'maintenance_reason', 'maintenance_since']);
        });
    }
};
