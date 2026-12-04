<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reservas de grupo: varias habitaciones del mismo alojamiento y fechas,
 * con un contacto que paga (una boda, un equipo, una agencia). Cada
 * habitación sigue siendo una reserva normal (planning, check-in, parte de
 * viajeros); el grupo las une para la rooming list, el cobro y la factura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservation_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('code', 12);
            $table->string('name', 120);
            $table->uuid('customer_id')->nullable();     // quien paga
            $table->string('contact_name', 160);
            $table->string('contact_email', 160)->nullable();
            $table->string('contact_phone', 32)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'code']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers');
        });

        Rls::enable('reservation_groups');

        Schema::table('reservations', function (Blueprint $table) {
            $table->uuid('group_id')->nullable();
            $table->index(['tenant_id', 'group_id']);
            $table->foreign(['tenant_id', 'group_id'])->references(['tenant_id', 'id'])->on('reservation_groups');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'group_id']);
            $table->dropIndex(['tenant_id', 'group_id']);
            $table->dropColumn('group_id');
        });
        Schema::dropIfExists('reservation_groups');
    }
};
