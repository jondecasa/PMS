<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TicketBAI: modelo 140 de Bizkaia y subsanación de ficheros rechazados.
 *
 * - legal_entities.tbai_epigrafe: epígrafe del IAE que pide el LROE de
 *   Bizkaia a las personas físicas y entidades en atribución de rentas
 *   (modelo 140, bloque Renta).
 * - ticketbai_records: un fichero de subsanación (servicio Zuzendu de Araba y
 *   Gipuzkoa) apunta al rechazado que corrige; «kind» admite «subsanacion».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_entities', function (Blueprint $table) {
            $table->string('tbai_epigrafe', 7)->nullable();
        });

        Schema::table('ticketbai_records', function (Blueprint $table) {
            $table->string('kind', 16)->change();              // alta | anulacion | subsanacion
            $table->uuid('corrects_record_id')->nullable();    // alta rechazada que subsana
        });
    }

    public function down(): void
    {
        Schema::table('ticketbai_records', function (Blueprint $table) {
            $table->dropColumn('corrects_record_id');
        });
        Schema::table('legal_entities', fn (Blueprint $table) => $table->dropColumn('tbai_epigrafe'));
    }
};
