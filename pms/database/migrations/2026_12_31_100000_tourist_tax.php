<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasa turística por comunidad.
 *
 * - properties.tourist_tax: reglas del alojamiento (comunidad, importe por
 *   persona y noche, tope de noches, edad exenta, reducciones).
 * - charges.tax_detail: cálculo guardado en el cargo de la tasa (personas,
 *   exentas, noches gravadas, importe) para el informe de liquidación.
 * - invoice_lines.not_subject: línea no sujeta a IVA (la tasa va en la factura
 *   pero fuera de la base imponible).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', fn (Blueprint $t) => $t->json('tourist_tax')->nullable());
        Schema::table('charges', fn (Blueprint $t) => $t->json('tax_detail')->nullable());
        Schema::table('invoice_lines', fn (Blueprint $t) => $t->boolean('not_subject')->default(false));
    }

    public function down(): void
    {
        Schema::table('invoice_lines', fn (Blueprint $t) => $t->dropColumn('not_subject'));
        Schema::table('charges', fn (Blueprint $t) => $t->dropColumn('tax_detail'));
        Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('tourist_tax'));
    }
};
