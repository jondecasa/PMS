<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Club de fidelización: el propietario define el club y sus niveles (con las
 * reglas para entrar y sus ventajas); cada cliente queda en el nivel que le
 * toca o en el que se le fije a mano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_clubs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->boolean('enabled')->default(false);
            $table->string('name', 80);
            $table->unsignedSmallInteger('period_months')->nullable(); // null = desde siempre
            $table->boolean('show_in_booking')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique('tenant_id');
        });
        Rls::enable('loyalty_clubs');

        Schema::create('loyalty_levels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->string('name', 60);
            $table->string('color', 7)->default('#c9a227');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->unsignedSmallInteger('min_stays')->default(0);
            $table->unsignedSmallInteger('min_nights')->default(0);
            $table->decimal('min_spent', 10, 2)->default(0);
            $table->string('match', 3)->default('any'); // any | all
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->text('benefits')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
        });
        Rls::enable('loyalty_levels');

        Schema::table('customers', function (Blueprint $table) {
            $table->uuid('loyalty_level_id')->nullable();
            $table->boolean('loyalty_locked')->default(false); // nivel fijado a mano (o fuera del club)
            $table->date('loyalty_since')->nullable();
            $table->index(['tenant_id', 'loyalty_level_id']);
            $table->foreign(['tenant_id', 'loyalty_level_id'])->references(['tenant_id', 'id'])->on('loyalty_levels'); // al borrar un nivel, antes se quita de los clientes
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->string('loyalty_level', 60)->nullable(); // nivel con el que se aplicó el descuento del club
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn('loyalty_level'));
        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'loyalty_level_id']);
            $table->dropIndex(['tenant_id', 'loyalty_level_id']);
            $table->dropColumn(['loyalty_level_id', 'loyalty_locked', 'loyalty_since']);
        });
        Schema::dropIfExists('loyalty_levels');
        Schema::dropIfExists('loyalty_clubs');
    }
};
