<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturación de la suscripción por alojamiento: una foto de uso, un cobro y
 * una factura por alojamiento y mes. Las fotos y cobros anteriores (de todo
 * el cliente) se quedan con property_id vacío.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['usage_snapshots', 'subscription_charges'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->uuid('property_id')->nullable();          // alojamiento en la celda del cliente
                $table->string('property_name', 160)->nullable(); // su nombre al facturar
            });
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['tenant_id', 'period']);
                $table->unique(['tenant_id', 'period', 'property_id']); // nunca dos cobros del mismo alojamiento y mes
            });
        }
    }

    public function down(): void
    {
        foreach (['usage_snapshots', 'subscription_charges'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['tenant_id', 'period', 'property_id']);
                $table->unique(['tenant_id', 'period']);
                $table->dropColumn(['property_id', 'property_name']);
            });
        }
    }
};
