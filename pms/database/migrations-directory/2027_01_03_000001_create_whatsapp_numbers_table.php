<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué cliente (y celda) usa cada número de WhatsApp Business. El webhook de
 * Meta llega a un único punto y trae el id del número: con esto se enruta al
 * cliente correcto sin leer datos de otros.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_numbers', function (Blueprint $table) {
            $table->string('phone_number_id', 64)->primary();
            $table->uuid('tenant_id');
            $table->string('cell_id', 64);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_numbers');
    }
};
