<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Channel manager (Channex):
 * - channel_connections: alojamiento conectado y su id de propiedad en Channex.
 * - channel_mappings: tipología → room type de Channex ('room') y
 *   tipología + plan → rate plan de Channex ('rate'; plan null = sin planes).
 * - channel_pending: rangos de fechas con cambios por enviar (disponibilidad o
 *   precios). Se agrupan y se envían cada minuto.
 * - channel_events: registro de lo que entra y sale (reservas, envíos, errores).
 * - reservations.channel_booking_id: id de la reserva en Channex y nº de
 *   habitación dentro de ella ("<booking_id>:<n>").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('channex_property_id', 64);
            $table->boolean('active')->default(true);
            $table->timestamp('last_push_at')->nullable();
            $table->timestamp('last_pull_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('channel_connections');

        Schema::create('channel_mappings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('kind', 8);                       // room | rate
            $table->uuid('unit_type_id');
            $table->uuid('rate_plan_id')->nullable();        // solo 'rate'; null = sin planes
            $table->string('channex_id', 64);
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'kind']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'unit_type_id'])->references(['tenant_id', 'id'])->on('unit_types')->cascadeOnDelete();
        });
        Rls::enable('channel_mappings');

        Schema::create('channel_pending', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('kind', 12);                      // availability | rates
            $table->date('date_from');
            $table->date('date_to');                         // incluida
            $table->timestamps();

            $table->index(['tenant_id', 'property_id']);
        });
        Rls::enable('channel_pending');

        Schema::create('channel_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('direction', 3);                  // in | out
            $table->string('kind', 24);                      // booking_new, booking_modified, booking_cancelled, availability, rates, setup
            $table->string('ref', 80)->nullable();           // id de la revisión de Channex (entradas)
            $table->string('status', 8);                     // ok | error
            $table->text('message');
            $table->json('payload')->nullable();
            $table->unsignedInteger('attempts')->default(1);
            $table->uuid('reservation_id')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'created_at']);
            $table->index(['tenant_id', 'ref']);
        });
        Rls::enable('channel_events');

        Schema::table('reservations', function (Blueprint $table) {
            $table->string('channel_booking_id', 80)->nullable();
            $table->index(['tenant_id', 'channel_booking_id']);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'channel_booking_id']);
            $table->dropColumn('channel_booking_id');
        });
        Schema::dropIfExists('channel_events');
        Schema::dropIfExists('channel_pending');
        Schema::dropIfExists('channel_mappings');
        Schema::dropIfExists('channel_connections');
    }
};
