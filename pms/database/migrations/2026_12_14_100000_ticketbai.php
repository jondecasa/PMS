<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TicketBAI (País Vasco): cada sociedad con domicilio fiscal en Araba, Bizkaia
 * o Gipuzkoa factura con TicketBAI en lugar de Verifactu.
 *
 * - legal_entities: sistema fiscal, territorio y certificado de firma (.p12,
 *   cifrado con la clave del cliente).
 * - ticketbai_records: ficheros TicketBAI firmados (alta y anulación). Las altas
 *   se encadenan con la firma de la anterior de la misma sociedad. Inmutables
 *   salvo su estado de envío.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_entities', function (Blueprint $table) {
            $table->string('tax_system', 12)->default('verifactu');  // verifactu | ticketbai
            $table->string('tbai_territory', 10)->nullable();        // araba | bizkaia | gipuzkoa
            $table->text('tbai_certificate')->nullable();            // PKCS#12 en base64, cifrado
            $table->text('tbai_certificate_password')->nullable();   // cifrada
            $table->json('tbai_certificate_info')->nullable();       // titular, NIF, caducidad (no secreto)
        });

        Schema::create('ticketbai_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('legal_entity_id');
            $table->uuid('invoice_id');
            $table->string('kind', 10);                   // alta | anulacion
            $table->unsignedInteger('sequence');          // orden de generación en la sociedad
            $table->string('territory', 10);
            $table->uuid('previous_record_id')->nullable(); // alta anterior encadenada
            $table->string('tbai_id', 60);                // TBAI-NIF-ddmmaa-13 car.-CRC
            $table->text('signature_value');              // ds:SignatureValue completo
            $table->longText('xml');                      // fichero firmado tal cual se envía
            $table->string('qr_url', 300)->nullable();
            $table->string('status', 12)->default('pending'); // pending | accepted | rejected
            $table->string('response_code', 60)->nullable();
            $table->text('response')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['legal_entity_id', 'sequence']);
            $table->index(['tenant_id', 'invoice_id']);
            $table->foreign(['tenant_id', 'legal_entity_id'])->references(['tenant_id', 'id'])->on('legal_entities');
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices');
        });

        Rls::enable('ticketbai_records');
    }

    public function down(): void
    {
        Schema::dropIfExists('ticketbai_records');
        Schema::table('legal_entities', fn (Blueprint $table) => $table->dropColumn([
            'tax_system', 'tbai_territory', 'tbai_certificate', 'tbai_certificate_password', 'tbai_certificate_info',
        ]));
    }
};
