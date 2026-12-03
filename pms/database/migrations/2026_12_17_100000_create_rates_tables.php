<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarifas:
 * - rate_plans: planes de cada alojamiento (estándar, no reembolsable, con
 *   desayuno…): un % sobre el precio de la noche y un suplemento por persona.
 * - rate_seasons: temporadas o fechas sueltas con precio propio (fijo o %) y
 *   restricciones (estancia mínima, cerrado a llegadas o salidas).
 * - unit_types: personas incluidas en el precio y suplemento por persona extra.
 * - properties: recargo de fin de semana (antes fijo, +20 %).
 * - reservations: plan elegido y precio de cada noche tal como se cobró.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('name', 80);
            $table->string('board', 12)->default('none');            // none | breakfast | half | full
            $table->boolean('refundable')->default(true);
            $table->decimal('percent', 6, 2)->default(0);            // sobre el precio de la noche: -10 = 10 % menos
            $table->decimal('per_guest', 8, 2)->default(0);          // por persona y noche (p. ej. desayuno)
            $table->boolean('is_default')->default(false);
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'property_id']);
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('rate_plans');

        Schema::create('rate_seasons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_type_id')->nullable();                 // null = todas las tipologías
            $table->string('name', 80);
            $table->date('starts_on');
            $table->date('ends_on');                                  // incluida (última noche)
            $table->decimal('price', 10, 2)->nullable();              // precio por noche fijo
            $table->decimal('percent', 6, 2)->nullable();             // o % sobre el precio base
            $table->unsignedSmallInteger('min_stay')->nullable();     // noches mínimas si se llega en estas fechas
            $table->boolean('closed_to_arrival')->default(false);
            $table->boolean('closed_to_departure')->default(false);
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'starts_on', 'ends_on']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'unit_type_id'])->references(['tenant_id', 'id'])->on('unit_types')->cascadeOnDelete();
        });
        Rls::enable('rate_seasons');

        Schema::table('unit_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('included_guests')->nullable(); // null = el precio incluye hasta la capacidad
            $table->decimal('extra_adult', 8, 2)->default(0);           // por noche
            $table->decimal('extra_child', 8, 2)->default(0);
        });
        Schema::table('properties', function (Blueprint $table) {
            $table->decimal('weekend_percent', 5, 2)->default(20);      // viernes y sábado
        });
        Schema::table('reservations', function (Blueprint $table) {
            // Sin clave foránea: un plan no se borra si tiene reservas (se desactiva).
            $table->uuid('rate_plan_id')->nullable();
            $table->json('nightly')->nullable();                        // [{date, price}] tal como se calculó
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn(['rate_plan_id', 'nightly']));
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn('weekend_percent'));
        Schema::table('unit_types', fn (Blueprint $table) => $table->dropColumn(['included_guests', 'extra_adult', 'extra_child']));
        Schema::dropIfExists('rate_seasons');
        Schema::dropIfExists('rate_plans');
    }
};
