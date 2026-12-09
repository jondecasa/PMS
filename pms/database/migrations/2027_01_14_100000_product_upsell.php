<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venta cruzada en el motor de reservas: los productos destacados salen en
 * una ventana al elegir habitación, con su foto, y los que se cobran por
 * unidad (botella de cava, cuna…) admiten elegir cuántos, hasta un máximo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('upsell')->default(false);
            $table->string('image', 40)->nullable();
            $table->unsignedSmallInteger('max_quantity')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['upsell', 'image', 'max_quantity']));
    }
};
