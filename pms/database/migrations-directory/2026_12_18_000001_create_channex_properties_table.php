<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué cliente (y celda) es dueño de cada propiedad de Channex. Los webhooks de
 * Channex llegan a un único punto y solo traen el id de propiedad: con esto se
 * enrutan al cliente correcto sin leer datos de otros.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channex_properties', function (Blueprint $table) {
            $table->string('channex_property_id', 64)->primary();
            $table->uuid('tenant_id');
            $table->string('cell_id', 64);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channex_properties');
    }
};
