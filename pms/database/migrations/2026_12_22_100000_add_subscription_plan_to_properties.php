<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suscripción por alojamiento: cada uno puede tener su tarifa y su forma de
 * pago, que asigna la plataforma. Vacío = la tarifa por defecto del cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('price_list', 20)->nullable();
            $table->string('billing_cycle', 10)->nullable(); // monthly | annual
        });
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $t) => $t->dropColumn(['price_list', 'billing_cycle']));
    }
};
