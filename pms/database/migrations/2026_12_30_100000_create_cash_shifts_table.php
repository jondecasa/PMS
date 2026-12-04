<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre de caja por turno y usuario.
 *
 * - cash_shifts: el turno de caja de un usuario en un alojamiento: fondo
 *   inicial al abrir; al cerrar, el efectivo esperado, el contado (con su
 *   desglose de billetes y monedas), el descuadre y los totales por forma de pago.
 * - cash_movements: entradas y salidas de efectivo que no son cobros
 *   (retirada a la caja fuerte, pago a un proveedor, cambio…).
 * - payments.cash_shift_id: el turno en el que se cobró.
 * - properties.require_cash_shift: para cobrar en efectivo hay que tener la caja abierta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('opened_at');
            $table->decimal('opening_float', 10, 2)->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->decimal('expected_cash', 10, 2)->nullable();
            $table->decimal('counted_cash', 10, 2)->nullable();
            $table->decimal('difference', 10, 2)->nullable();
            $table->decimal('counted_card', 10, 2)->nullable();   // total del datáfono, para cotejar
            $table->json('totals')->nullable();                   // forma de pago => importe
            $table->json('count_detail')->nullable();             // billete o moneda => unidades
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'property_id', 'opened_at']);
            $table->index(['tenant_id', 'user_id', 'closed_at']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('cash_shifts');

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('cash_shift_id');
            $table->uuid('property_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('amount', 10, 2);   // + entrada, − salida
            $table->string('concept', 160);
            $table->timestamps();

            $table->index(['tenant_id', 'cash_shift_id']);
            $table->foreign(['tenant_id', 'cash_shift_id'])->references(['tenant_id', 'id'])->on('cash_shifts')->cascadeOnDelete();
        });
        Rls::enable('cash_movements');

        Schema::table('payments', function (Blueprint $table) {
            $table->uuid('cash_shift_id')->nullable();
            $table->index(['tenant_id', 'cash_shift_id']);
        });
        Schema::table('properties', function (Blueprint $table) {
            $table->boolean('require_cash_shift')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('require_cash_shift'));
        Schema::table('payments', function (Blueprint $t) {
            $t->dropIndex(['tenant_id', 'cash_shift_id']);
            $t->dropColumn('cash_shift_id');
        });
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_shifts');
    }
};
