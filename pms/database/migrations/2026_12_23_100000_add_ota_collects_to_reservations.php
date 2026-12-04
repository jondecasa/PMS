<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quién cobra una reserva de OTA (payment_collect de Channex): true = la
 * cobra el canal; false = se cobra en el alojamiento; null = no se sabe.
 * Lo usa el parte de viajeros para declarar el tipo de pago.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->boolean('ota_collects')->nullable());
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn('ota_collects'));
    }
};
