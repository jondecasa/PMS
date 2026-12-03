<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobros a huéspedes: el dinero va directo a la cuenta de cada sociedad
 * fiscal del cliente (Stripe Connect Standard o Redsys de su banco).
 * El PMS no toca el dinero ni cobra comisión.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('legal_entity_id');
            $table->string('provider', 10);               // stripe | redsys
            $table->string('status', 12)->default('pending'); // pending | active | disabled
            $table->string('stripe_account_id', 64)->nullable();
            $table->string('redsys_merchant_code', 12)->nullable(); // FUC
            $table->string('redsys_terminal', 3)->nullable();
            $table->text('redsys_secret')->nullable();      // clave SHA-256, cifrada con la clave del cliente
            $table->string('environment', 4)->default('test'); // test | live
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique('legal_entity_id');              // una cuenta de cobro por sociedad
            $table->foreign(['tenant_id', 'legal_entity_id'])->references(['tenant_id', 'id'])->on('legal_entities');
        });

        Schema::create('guest_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('reservation_id');
            $table->uuid('payment_account_id');
            $table->string('provider', 10);
            $table->string('kind', 10);                     // charge | preauth
            $table->decimal('amount', 10, 2);
            $table->decimal('captured_amount', 10, 2)->default(0);
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->string('status', 12)->default('pending'); // pending | paid | authorized | released | failed | expired
            $table->string('description', 200);
            $table->string('token_hash', 64)->nullable();     // enlace de pago (solo el hash)
            $table->timestamp('expires_at')->nullable();
            $table->string('order', 12)->nullable();           // Redsys Ds_Order
            $table->string('provider_ref', 80)->nullable();     // Stripe payment_intent / Redsys autorización
            $table->string('checkout_ref', 80)->nullable();     // Stripe checkout session
            $table->string('failure_message', 200)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'token_hash']);
            $table->unique(['payment_account_id', 'order']);
            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations');
            $table->foreign(['tenant_id', 'payment_account_id'])->references(['tenant_id', 'id'])->on('payment_accounts');
        });

        Rls::enable('payment_accounts');
        Rls::enable('guest_payments');
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_payments');
        Schema::dropIfExists('payment_accounts');
    }
};
