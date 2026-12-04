<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha de cliente (CRM): una persona que reserva, con su historial en todos
 * los alojamientos de la cuenta, sus preferencias, notas internas y marcas
 * (VIP, lista negra). Cada reserva apunta a su cliente; se reconoce por email
 * o teléfono (Customers::link).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->string('name', 160);
            $table->string('email', 160)->nullable();     // en minúsculas
            $table->string('phone', 32)->nullable();
            $table->string('phone_key', 16)->nullable();  // últimos 9 dígitos, para reconocerlo
            $table->string('locale', 2)->nullable();
            $table->string('country', 2)->nullable();
            $table->text('preferences')->nullable();      // almohada, planta alta, alergias...
            $table->text('notes')->nullable();            // internas, no las ve el huésped
            $table->boolean('vip')->default(false);
            $table->boolean('blocked')->default(false);   // lista negra
            $table->string('blocked_reason', 200)->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'email']);
            $table->index(['tenant_id', 'phone_key']);
            $table->index(['tenant_id', 'name']);
        });

        Rls::enable('customers');

        Schema::table('reservations', function (Blueprint $table) {
            $table->uuid('customer_id')->nullable();
            $table->index(['tenant_id', 'customer_id']);
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'customer_id']);
            $table->dropIndex(['tenant_id', 'customer_id']);
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('customers');
    }
};
