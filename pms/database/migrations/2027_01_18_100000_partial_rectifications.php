<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rectificativas parciales: cada línea de una rectificativa apunta a la línea
 * de la factura original que corrige. Así se sabe cuánto queda por rectificar
 * de cada línea y cuándo la original queda rectificada del todo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->uuid('rectifies_line_id')->nullable();
            $table->index(['tenant_id', 'rectifies_line_id']);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', fn (Blueprint $table) => $table->dropColumn('rectifies_line_id'));
    }
};
