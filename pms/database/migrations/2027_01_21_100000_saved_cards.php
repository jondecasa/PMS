<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarjetas guardadas para cargos posteriores de una estancia (consumos,
 * daños, cargos tras la salida). La tarjeta la guarda la pasarela (Stripe:
 * cliente + método de pago en la cuenta del hotel; Redsys: token COF); aquí
 * solo su referencia, cifrada con la clave del cliente, y la marca y los
 * cuatro últimos dígitos para mostrarla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_cards', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('reservation_id');
            $table->uuid('payment_account_id');
            $table->uuid('guest_payment_id');            // el pago con el que el huésped la guardó
            $table->string('provider', 10);
            $table->string('brand', 20)->nullable();
            $table->string('last4', 4)->nullable();
            $table->unsignedSmallInteger('exp_month')->nullable();
            $table->unsignedSmallInteger('exp_year')->nullable();
            $table->text('secret')->nullable();          // referencia en la pasarela (cifrada); null al borrarla
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique('guest_payment_id');
            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations');
            $table->foreign(['tenant_id', 'payment_account_id'])->references(['tenant_id', 'id'])->on('payment_accounts');
        });
        Rls::enable('saved_cards');

        Schema::table('guest_payments', function (Blueprint $table) {
            $table->boolean('save_card')->default(false);   // el huésped acepta guardarla al pagar
            $table->uuid('saved_card_id')->nullable();        // cargo hecho con una tarjeta guardada
        });
    }

    public function down(): void
    {
        Schema::table('guest_payments', fn (Blueprint $t) => $t->dropColumn(['save_card', 'saved_card_id']));
        Schema::dropIfExists('saved_cards');
    }
};
