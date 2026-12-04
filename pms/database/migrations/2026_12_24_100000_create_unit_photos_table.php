<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotos de cada unidad (habitación, apartamento...): una o varias, en orden;
 * la primera es la portada. El fichero va en el almacenamiento del cliente
 * (tenants/{id}/fotos/...), en tamaño grande y miniatura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('unit_id');
            $table->unsignedSmallInteger('sort')->default(0);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedInteger('size');          // bytes de la versión grande
            $table->string('original_name', 160)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'unit_id', 'sort']);
            $table->foreign(['tenant_id', 'unit_id'])->references(['tenant_id', 'id'])->on('units')->cascadeOnDelete();
        });

        Rls::enable('unit_photos');
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_photos');
    }
};
