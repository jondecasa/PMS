<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Parte de viajeros real a SES.Hospedajes (RD 933/2021, servicio web del
 * Ministerio del Interior, especificación v3.1.2).
 *
 *  - Sociedad: código de arrendador y usuario/contraseña del servicio web
 *    (la contraseña, cifrada con la clave del cliente).
 *  - Huésped: los datos que exige el parte y que no se recogían (segundo
 *    apellido, soporte del documento, domicilio, contacto y parentesco de
 *    los menores). Los personales, cifrados.
 *  - Reserva: lote enviado, código de comunicación asignado y último error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_entities', function (Blueprint $table) {
            $table->string('ses_landlord_code', 10)->nullable();   // codigoArrendador
            $table->string('ses_ws_user', 50)->nullable();
            $table->text('ses_ws_password')->nullable();           // cifrada (TenantEncrypted)
        });

        Schema::table('guests', function (Blueprint $table) {
            $table->string('second_last_name', 50)->nullable();
            $table->text('document_support')->nullable();          // número de soporte (DNI/NIE), cifrado
            $table->text('address')->nullable();                   // calle y número, cifrado
            $table->string('postal_code', 20)->nullable();
            $table->string('municipality_code', 5)->nullable();    // INE, si el país es España
            $table->string('municipality_name', 100)->nullable();  // fuera de España
            $table->string('country', 2)->nullable();              // ISO 3166-1 alfa-2 del domicilio
            $table->text('phone')->nullable();                     // cifrado
            $table->text('email')->nullable();                     // cifrado
            $table->string('kinship', 5)->nullable();              // parentesco (menores)
        });
        // Los menores pueden no tener documento.
        Schema::table('guests', fn (Blueprint $table) => $table->text('document_number')->nullable()->change());

        Schema::table('reservations', function (Blueprint $table) {
            $table->string('ses_lot', 36)->nullable();
            $table->string('ses_error', 1000)->nullable();
            $table->timestamp('ses_submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn(['ses_lot', 'ses_error', 'ses_submitted_at']));
        Schema::table('guests', fn (Blueprint $t) => $t->dropColumn([
            'second_last_name', 'document_support', 'address', 'postal_code', 'municipality_code',
            'municipality_name', 'country', 'phone', 'email', 'kinship',
        ]));
        Schema::table('legal_entities', fn (Blueprint $t) => $t->dropColumn(['ses_landlord_code', 'ses_ws_user', 'ses_ws_password']));
    }
};
