<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comunicaciones de reservas a SES.Hospedajes (RD 933/2021): cada alta de una
 * reserva (RH) y cada anulación es una fila, con su lote y el código que da el
 * Ministerio. Si la reserva cambia de fechas o de personas, la comunicación
 * anterior se anula y se envía otra; si se cancela, se anula.
 *
 * Cada sociedad elige qué reservas comunica: ninguna, las directas (las de
 * las OTA las comunica la plataforma) o todas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ses_communications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('reservation_id');
            $table->string('type', 2)->default('RH');       // RH: reserva de hospedaje
            $table->char('operation', 1);                    // A: alta, B: anulación
            $table->uuid('cancels_id')->nullable();          // la alta que anula (operación B)
            $table->string('status', 12)->default('queued'); // queued | submitted | sent | failed | cancelled | discarded
            $table->string('fingerprint', 64)->nullable();   // datos comunicados (para saber si cambian)
            $table->string('lot', 36)->nullable();
            $table->string('reference', 36)->nullable();     // código de comunicación del Ministerio
            $table->string('error', 1000)->nullable();
            $table->timestamp('voided_at')->nullable();      // la reserva cambió o se canceló: hay que anularla
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'reservation_id']);
            $table->index(['tenant_id', 'status']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });
        Rls::enable('ses_communications');

        Schema::table('legal_entities', function (Blueprint $table) {
            $table->string('ses_bookings', 6)->default('direct'); // off | direct | all
        });
    }

    public function down(): void
    {
        Schema::table('legal_entities', fn (Blueprint $t) => $t->dropColumn('ses_bookings'));
        Schema::dropIfExists('ses_communications');
    }
};
