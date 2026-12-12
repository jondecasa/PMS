<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobros de las ventas del TPV (sin reserva): un cobro puede ser de una
 * reserva o de una factura de venta. Así lo cobrado con tarjeta en el TPV
 * entra en el turno de caja (para cotejar el datáfono) y en el informe de caja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->uuid('reservation_id')->nullable()->change();
            $table->uuid('invoice_id')->nullable();   // factura de venta del TPV
            $table->index(['tenant_id', 'invoice_id']);
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices');
        });
        DB::statement('alter table payments add constraint payments_reservation_or_invoice check (reservation_id is not null or invoice_id is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table payments drop constraint payments_reservation_or_invoice');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'invoice_id']);
            $table->dropIndex(['tenant_id', 'invoice_id']);
            $table->dropColumn('invoice_id');
        });
    }
};
