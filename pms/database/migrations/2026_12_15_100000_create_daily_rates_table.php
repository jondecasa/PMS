<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calendario de precios: precio por noche de una tipología en un alojamiento
 * y una fecha concreta. Es la base del modelo ARI estándar (tarifas,
 * restricciones y disponibilidad por fecha). Una noche sin fila usa el
 * precio por defecto (el de la unidad o el de su tipología).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_type_id');
            $table->date('date');
            $table->decimal('price', 10, 2);
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'unit_type_id', 'date']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'unit_type_id'])->references(['tenant_id', 'id'])->on('unit_types')->cascadeOnDelete();
        });

        Rls::enable('daily_rates');
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_rates');
    }
};
