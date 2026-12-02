<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Varios alojamientos por cliente.
 *
 *   Cliente (cuenta) ─┬─ Sociedad fiscal (NIF: series de factura, Verifactu)
 *                     │      └─ Alojamiento (SES, tasa turística, unidades, planning)
 *                     └─ Usuarios: todos los alojamientos o solo algunos
 *
 * Los datos existentes se migran: cada cliente recibe una sociedad con los
 * datos fiscales que tenían sus alojamientos y sus usuarios conservan el
 * acceso a todo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_entities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->string('name');                       // razón social
            $table->string('tax_id', 20)->nullable();     // NIF/CIF
            $table->string('address')->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('city')->nullable();
            $table->string('province')->nullable();
            $table->string('country', 2)->default('ES');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'tax_id']);
        });
        Rls::enable('legal_entities');

        Schema::table('properties', function (Blueprint $table) {
            $table->uuid('legal_entity_id')->nullable();
            $table->string('type', 20)->default('hotel'); // hotel | apartamentos | rural | hostal | albergue | camping
            $table->foreign(['tenant_id', 'legal_entity_id'])->references(['tenant_id', 'id'])->on('legal_entities');
        });

        Schema::table('users', function (Blueprint $table) {
            // Mínimo privilegio: un usuario nuevo no ve ningún alojamiento hasta que se le asigne.
            $table->boolean('all_properties')->default(false);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('property_user', function (Blueprint $table) {
            Rls::column($table);
            $table->unsignedBigInteger('user_id');
            $table->uuid('property_id');
            $table->primary(['user_id', 'property_id']);

            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('property_user');

        Rls::forEachTenant(function (string $tenantId) {
            $first = DB::table('properties')->where('tenant_id', $tenantId)->orderBy('created_at')->first();
            if ($first) {
                $entityId = (string) Str::uuid();
                DB::table('legal_entities')->insert([
                    'id' => $entityId,
                    'tenant_id' => $tenantId,
                    'name' => $first->legal_name ?: $first->name,
                    'tax_id' => $first->tax_id,
                    'city' => $first->city,
                    'province' => $first->province,
                    'country' => $first->country,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('properties')->where('tenant_id', $tenantId)->update(['legal_entity_id' => $entityId]);
            }
            DB::table('users')->where('tenant_id', $tenantId)->update(['all_properties' => true]);
        });

        Schema::table('properties', function (Blueprint $table) {
            $table->dropColumn(['legal_name', 'tax_id']); // ahora viven en la sociedad fiscal
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('legal_name')->nullable();
            $table->string('tax_id', 20)->nullable();
        });
        Schema::dropIfExists('property_user');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'id']);
            $table->dropColumn('all_properties');
        });
        Schema::table('properties', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'legal_entity_id']);
            $table->dropColumn(['legal_entity_id', 'type']);
        });
        Schema::dropIfExists('legal_entities');
    }
};
