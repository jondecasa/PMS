<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Encuesta de Ocupación Hotelera del INE: datos del establecimiento que pide
 * la cabecera (tipo, categoría, n.º de registro, código postal, municipio,
 * teléfono, web, plazas) y el personal ocupado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', fn (Blueprint $t) => $t->json('ine_survey')->nullable());
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('ine_survey'));
    }
};
