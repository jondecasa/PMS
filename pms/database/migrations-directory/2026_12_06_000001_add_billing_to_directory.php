<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suscripción en el directorio (plano de control): es la relación comercial
 * con cada cliente, no un dato operativo de la celda.
 *
 * - tenants.price_list: versión de tarifa con la que contrató (se respeta).
 * - usage_snapshots: unidades facturables de cada cliente por mes y el
 *   importe calculado; base para cobrar (Stripe, remesas SEPA...).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('price_list', 20)->nullable();
            $table->string('billing_cycle', 10)->default('monthly'); // monthly | annual
        });
        DB::table('tenants')->whereNull('price_list')->update(['price_list' => config('billing.current')]);

        Schema::create('usage_snapshots', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->char('period', 7);                   // AAAA-MM
            $table->unsignedInteger('billable_units');
            $table->unsignedInteger('properties');
            $table->string('price_list', 20);
            $table->string('billing_cycle', 10);
            $table->decimal('monthly_amount', 10, 2);    // sin IVA
            $table->json('quote');                       // desglose completo
            $table->string('cell_id', 64);
            $table->timestamps();

            $table->unique(['tenant_id', 'period']);
            $table->foreign('tenant_id')->references('id')->on('tenants');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_snapshots');
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['price_list', 'billing_cycle']);
        });
    }
};
