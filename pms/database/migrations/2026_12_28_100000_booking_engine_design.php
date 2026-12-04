<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motor de reservas más completo y configurable:
 *
 * - unit_types: metros cuadrados y servicios (wifi, bañera, terraza…) que se
 *   ven en los resultados.
 * - rate_plans: si se vende en la web, texto para el huésped y hasta cuántos
 *   días antes de la llegada se cancela gratis.
 * - properties.booking_design: aspecto de la página (colores, letra, logo,
 *   imagen de portada, textos y contacto).
 * - promo_codes: códigos promocionales con % de descuento por alojamiento.
 * - reservations.promo_code: el código con el que se reservó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unit_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('size_m2')->nullable();
            $table->json('amenities')->nullable();
        });
        Schema::table('rate_plans', function (Blueprint $table) {
            $table->boolean('online')->default(true);
            $table->string('description', 300)->nullable();
            $table->unsignedSmallInteger('cancel_days')->nullable();
        });
        Schema::table('properties', function (Blueprint $table) {
            $table->json('booking_design')->nullable();
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->string('promo_code', 30)->nullable();
        });

        Schema::create('promo_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('code', 30);
            $table->decimal('percent', 5, 2);
            $table->date('stay_from')->nullable();
            $table->date('stay_to')->nullable();
            $table->unsignedSmallInteger('min_nights')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('uses')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'property_id', 'code']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('promo_codes');
    }

    public function down(): void
    {
        Schema::dropIfExists('promo_codes');
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn('promo_code'));
        Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('booking_design'));
        Schema::table('rate_plans', fn (Blueprint $t) => $t->dropColumn(['online', 'description', 'cancel_days']));
        Schema::table('unit_types', fn (Blueprint $t) => $t->dropColumn(['size_m2', 'amenities']));
    }
};
