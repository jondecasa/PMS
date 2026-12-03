<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tarifas de la suscripción en el directorio, para gestionarlas desde la
 * sección Plataforma. Se cargan al principio con las de config/billing.php.
 *
 * Una tarifa no se modifica una vez creada (los clientes conservan la suya);
 * para cambiar precios se crea otra y se marca como vigente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_lists', function (Blueprint $table) {
            $table->string('version', 20)->primary();
            $table->string('name');
            $table->char('currency', 3)->default('EUR');
            $table->decimal('base_fee', 10, 2);           // fijo mensual por cuenta
            $table->decimal('floor_per_unit', 10, 2);     // ninguna unidad por debajo
            $table->json('linear')->nullable();           // {first, last, until_unit}
            $table->json('tiers')->nullable();            // [[hasta, precio], …, [null, precio]]
            $table->decimal('annual_discount', 5, 4);     // 0.15 = 15 %
            $table->decimal('vat_rate', 5, 2);
            $table->boolean('is_current')->default(false);
            $table->timestamps();
        });

        $now = now();
        foreach (config('billing.price_lists', []) as $version => $c) {
            DB::table('price_lists')->insert([
                'version' => $version,
                'name' => $c['name'],
                'currency' => $c['currency'] ?? 'EUR',
                'base_fee' => $c['base_fee'],
                'floor_per_unit' => $c['floor_per_unit'],
                'linear' => isset($c['linear']) ? json_encode($c['linear']) : null,
                'tiers' => isset($c['tiers']) ? json_encode($c['tiers']) : null,
                'annual_discount' => $c['annual_discount'],
                'vat_rate' => $c['vat_rate'],
                'is_current' => $version === config('billing.current'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('price_lists');
    }
};
