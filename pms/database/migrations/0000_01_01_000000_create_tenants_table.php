<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Clientes alojados en ESTA celda (copia local del directorio, mismo UUID).
 * Sin RLS: la consulta el middleware antes de saber qué cliente es.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 63)->unique();
            $table->string('name');
            $table->string('status', 16)->default('active');
            $table->text('wrapped_key')->nullable(); // clave de datos envuelta por la clave maestra
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
