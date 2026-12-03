<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobro de la suscripción con Stripe (en el directorio: es la relación
 * comercial con cada cliente).
 *
 * - tenants: su cliente en Stripe, el método de pago y el estado de cobro.
 * - subscription_charges: un cobro por cliente y mes, con su factura de Stripe.
 * - stripe_events: eventos de webhook ya procesados (idempotencia).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('stripe_customer_id', 64)->nullable()->unique();
            $table->string('billing_email')->nullable();
            $table->string('payment_method', 80)->nullable();          // "Visa ···4242", "SEPA ···3000"
            $table->string('billing_status', 16)->default('no_method'); // no_method | active | past_due
        });

        Schema::create('subscription_charges', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->char('period', 7);                    // AAAA-MM
            $table->unsignedBigInteger('usage_snapshot_id');
            $table->decimal('net', 10, 2);
            $table->decimal('vat', 10, 2);
            $table->decimal('total', 10, 2);
            $table->json('lines');
            $table->string('status', 16)->default('pending'); // pending | open | paid | failed | void
            $table->string('stripe_invoice_id', 64)->nullable()->unique();
            $table->string('hosted_invoice_url')->nullable();
            $table->string('failure_message')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'period']); // nunca dos cobros del mismo mes
            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('usage_snapshot_id')->references('id')->on('usage_snapshots');
        });

        Schema::create('stripe_events', function (Blueprint $table) {
            $table->string('id', 80)->primary();         // evt_...
            $table->string('type', 80);
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_events');
        Schema::dropIfExists('subscription_charges');
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropUnique(['stripe_customer_id']);
            $table->dropColumn(['stripe_customer_id', 'billing_email', 'payment_method', 'billing_status']);
        });
    }
};
