<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp al huésped (WhatsApp Cloud API de Meta):
 * - whatsapp_accounts: el número de WhatsApp Business de cada alojamiento
 *   (id del número en Meta y token de acceso, cifrado).
 * - whatsapp_templates: por alojamiento y tipo de mensaje (confirmación,
 *   recordatorio, llegada, reseña), la plantilla aprobada en Meta, los
 *   marcadores que lleva en orden y si se envía sola (con el horario de los emails).
 * - whatsapp_messages: lo enviado y lo recibido, con su estado de entrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('phone_number_id', 64);
            $table->string('display_phone', 32)->nullable();
            $table->text('access_token');                       // cifrado con la clave del cliente
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('whatsapp_accounts');

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('kind', 16);                         // confirmation | reminder | arrival | review
            $table->boolean('enabled')->default(false);         // se envía sola
            $table->string('name', 120);                        // nombre de la plantilla en Meta
            $table->json('params');                             // marcadores de {{1}}, {{2}}…
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'kind']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('whatsapp_templates');

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('reservation_id')->nullable();
            $table->string('direction', 3);                     // out | in
            $table->string('kind', 16)->nullable();             // tipo de plantilla, o null si es texto libre
            $table->boolean('manual')->default(false);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('phone', 20);                        // del huésped, solo dígitos con prefijo
            $table->text('body')->nullable();
            $table->string('wa_id', 128)->nullable();           // id del mensaje en WhatsApp
            $table->string('status', 10);                       // sent | delivered | read | failed | skipped | received
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'reservation_id']);
            $table->index(['tenant_id', 'property_id', 'phone', 'direction']);
            $table->index('wa_id');
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });
        Rls::enable('whatsapp_messages');
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_templates');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
