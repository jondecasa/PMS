<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión nocturna automática: a las 4:00 (hora del alojamiento) las
 * unidades limpias con huésped que no sale ese día pasan a «Por revisar».
 * Se activa por alojamiento; la última fecha evita repetirla el mismo día.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->boolean('auto_inspect_stayovers')->default(false);
            $table->date('auto_inspect_last_run')->nullable(); // fecha local de la última pasada
        });
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn(['auto_inspect_stayovers', 'auto_inspect_last_run']));
    }
};
