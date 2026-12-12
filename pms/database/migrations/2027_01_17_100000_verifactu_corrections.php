<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección de registros Verifactu rechazados: el registro rechazado no se
 * toca; se genera otro nuevo, encadenado al último, que apunta al que corrige
 * (Subsanacion / RechazoPrevio / SinRegistroPrevio, según el caso).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verifactu_records', function (Blueprint $table) {
            $table->uuid('corrects_record_id')->nullable();
            $table->string('flags', 60)->nullable(); // p. ej. "Subsanacion=S;RechazoPrevio=X"
            $table->unique('corrects_record_id');    // un rechazado se corrige una sola vez
            $table->foreign('corrects_record_id')->references('id')->on('verifactu_records');
        });
    }

    public function down(): void
    {
        Schema::table('verifactu_records', function (Blueprint $table) {
            $table->dropForeign(['corrects_record_id']);
            $table->dropUnique(['corrects_record_id']);
            $table->dropColumn(['corrects_record_id', 'flags']);
        });
    }
};
