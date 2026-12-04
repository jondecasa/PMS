<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cargos extra de la ficha (restauración, minibar, parking...).
 *
 * Nunca se borran: se anulan con motivo, autor y fecha, para que la ficha
 * sea auditable y facturable (Verifactu). Importes con IVA incluido; se
 * guarda el tipo de IVA de cada línea para la factura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('reservation_id');
            $table->string('category', 20);              // restauracion | minibar | parking | lavanderia | actividad | otros
            $table->string('concept', 120);
            $table->decimal('quantity', 8, 2);
            $table->decimal('unit_price', 10, 2);         // IVA incluido
            $table->decimal('amount', 10, 2);             // quantity * unit_price, redondeado a céntimos
            $table->decimal('vat_rate', 5, 2);            // 10.00, 21.00...
            $table->date('service_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });

        Rls::enable('charges');

        Schema::table('reservations', function (Blueprint $table) {
            // Suma de cargos no anulados; se recalcula en la misma transacción que cada cambio.
            $table->decimal('extras', 10, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn('extras'));
        Schema::dropIfExists('charges');
    }
};
