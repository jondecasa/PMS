<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venta cerrada en los canales por impago de la suscripción: mientras está
 * marcado, a Channex se le manda disponibilidad 0. Al cambiar, se reenvía todo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->boolean('closed_for_billing')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('channel_connections', fn (Blueprint $table) => $table->dropColumn('closed_for_billing'));
    }
};
