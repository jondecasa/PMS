<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cambios hechos en el PMS sobre reservas de OTA:
 *  - channel_notice: lo que la OTA aún tiene distinto (fechas, tipología,
 *    estado) porque Channex no deja cambiarlo desde el PMS; se hace a mano en
 *    el canal. Se borra al marcarlo como hecho o al llegar una revisión de la OTA.
 *  - card_invalid_at: cuándo se avisó a Booking.com de que la tarjeta no es
 *    válida (para poder cancelar por ese motivo pasado el plazo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $t) {
            $t->jsonb('channel_notice')->nullable();
            $t->timestamp('card_invalid_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn(['channel_notice', 'card_invalid_at']));
    }
};
