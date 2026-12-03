<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de limpieza: cada cambio de estado de una unidad (quién, cuándo,
 * de qué a qué). Las salidas que la dejan «por limpiar» también se apuntan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('housekeeping_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->string('from_status', 16);
            $table->string('to_status', 16);
            $table->string('source', 12)->default('manual'); // manual | checkout
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120)->nullable();    // se conserva aunque se borre el usuario
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'property_id', 'created_at']);
            $table->index(['tenant_id', 'unit_id', 'created_at']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties');
            $table->foreign(['tenant_id', 'unit_id'])->references(['tenant_id', 'id'])->on('units')->cascadeOnDelete();
        });

        Rls::enable('housekeeping_logs');
    }

    public function down(): void
    {
        Schema::dropIfExists('housekeeping_logs');
    }
};
