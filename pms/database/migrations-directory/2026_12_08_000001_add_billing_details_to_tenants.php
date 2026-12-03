<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Datos fiscales del cliente para la factura de la suscripción, y el enlace
 * de cada cobro con su factura legal (Verifactu) emitida por la plataforma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('billing_name')->nullable();
            $table->string('billing_tax_id', 20)->nullable();
            $table->string('billing_address')->nullable();
            $table->string('billing_country', 2)->nullable();
        });

        Schema::table('subscription_charges', function (Blueprint $table) {
            $table->uuid('platform_invoice_id')->nullable();
            $table->string('invoice_number', 40)->nullable();
            $table->string('invoice_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_charges', fn (Blueprint $table) => $table->dropColumn(['platform_invoice_id', 'invoice_number', 'invoice_error']));
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['billing_name', 'billing_tax_id', 'billing_address', 'billing_country']));
    }
};
