<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parte de gobernanta: tareas hechas en cada unidad cada día (quién y
 * cuándo), y la hora prevista y las observaciones del día. Los días sin
 * alquilar a partir de los que hay que abrir los grifos se configuran por
 * alojamiento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('housekeeping_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->date('date');
            $table->string('task', 16); // towels | sheets | extra | amenities | faucets | windows
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120)->nullable(); // se conserva aunque se borre el usuario
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['tenant_id', 'unit_id', 'date', 'task']);
            $table->index(['tenant_id', 'property_id', 'date']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties');
            $table->foreign(['tenant_id', 'unit_id'])->references(['tenant_id', 'id'])->on('units')->cascadeOnDelete();
        });
        Rls::enable('housekeeping_tasks');

        Schema::create('housekeeping_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->date('date');
            $table->string('planned_time', 5)->nullable(); // HH:MM
            $table->string('note', 500)->nullable();
            $table->string('user_name', 120)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'unit_id', 'date']);
            $table->index(['tenant_id', 'property_id', 'date']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties');
            $table->foreign(['tenant_id', 'unit_id'])->references(['tenant_id', 'id'])->on('units')->cascadeOnDelete();
        });
        Rls::enable('housekeeping_notes');

        Schema::table('properties', function (Blueprint $table) {
            $table->unsignedSmallInteger('faucets_idle_days')->default(7);
        });
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn('faucets_idle_days'));
        Schema::dropIfExists('housekeeping_notes');
        Schema::dropIfExists('housekeeping_tasks');
    }
};
