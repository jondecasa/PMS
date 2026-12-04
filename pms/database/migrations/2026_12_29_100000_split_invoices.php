<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dividir la cuenta: una reserva puede tener varias facturas, cada una con
 * parte de la ficha (p. ej. la empresa paga el alojamiento y el huésped los
 * extras).
 *
 * - reservations.stay_invoice_id: factura que lleva la línea de alojamiento.
 * - charges.invoice_id: factura que lleva cada cargo.
 * - reservations.invoice_id sigue indicando que la ficha está cerrada: se
 *   pone cuando ya no queda nada por facturar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->uuid('stay_invoice_id')->nullable();
            $table->index(['tenant_id', 'stay_invoice_id']);
        });
        Schema::table('charges', function (Blueprint $table) {
            $table->uuid('invoice_id')->nullable();
            $table->index(['tenant_id', 'invoice_id']);
        });

        // Lo ya facturado entero: el alojamiento y sus cargos vigentes van en esa factura.
        DB::statement('UPDATE reservations SET stay_invoice_id = invoice_id WHERE invoice_id IS NOT NULL');
        DB::statement('UPDATE charges SET invoice_id = (SELECT r.invoice_id FROM reservations r WHERE r.id = charges.reservation_id)
            WHERE voided_at IS NULL AND invoice_id IS NULL
              AND EXISTS (SELECT 1 FROM reservations r WHERE r.id = charges.reservation_id AND r.invoice_id IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::table('charges', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'invoice_id']);
            $table->dropColumn('invoice_id');
        });
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'stay_invoice_id']);
            $table->dropColumn('stay_invoice_id');
        });
    }
};
