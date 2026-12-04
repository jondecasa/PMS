<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de productos y extras de cada alojamiento (desayuno, parking,
 * cuna, late check-out...): botones de cargo rápido en la ficha y, si se
 * marca, extras que el huésped añade en el motor de reservas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->string('category', 20);               // categoría de cargo (marca el IVA)
            $table->decimal('price', 10, 2);              // IVA incluido
            $table->string('pricing', 20)->default('unit'); // unit | night | person_night
            $table->boolean('active')->default(true);
            $table->boolean('online')->default(false);    // se ofrece en el motor de reservas
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'sort']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });

        Rls::enable('products');

        Schema::table('charges', function (Blueprint $table) {
            // Producto del catálogo del que sale el cargo (el concepto y el precio se copian).
            $table->uuid('product_id')->nullable();
            $table->index(['tenant_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::table('charges', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'product_id']);
            $table->dropColumn('product_id');
        });
        Schema::dropIfExists('products');
    }
};
