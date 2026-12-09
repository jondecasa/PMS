<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correo propio de cada alojamiento:
 * - mail_accounts: dirección, servidor de salida (SMTP) y de entrada (IMAP); contraseñas cifradas.
 * - mail_messages: emails recibidos (de huéspedes), enlazados a su reserva y cliente.
 * - mail_alerts: avisos por email al equipo (reserva nueva, cancelación, respuesta de huésped…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('email', 190);
            $table->string('from_name', 120)->nullable();
            $table->string('smtp_host', 190);
            $table->unsignedSmallInteger('smtp_port')->default(587);
            $table->string('smtp_encryption', 8)->default('tls'); // tls | ssl | none
            $table->string('smtp_username', 190)->nullable();
            $table->text('smtp_password')->nullable();
            $table->boolean('imap_enabled')->default(false);
            $table->string('imap_host', 190)->nullable();
            $table->unsignedSmallInteger('imap_port')->default(993);
            $table->string('imap_encryption', 8)->default('ssl');
            $table->string('imap_username', 190)->nullable();
            $table->text('imap_password')->nullable();
            $table->string('imap_folder', 120)->default('INBOX');
            $table->unsignedBigInteger('imap_last_uid')->nullable();
            $table->timestamp('smtp_checked_at')->nullable();
            $table->text('smtp_error')->nullable();
            $table->timestamp('imap_checked_at')->nullable();
            $table->text('imap_error')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('mail_accounts');

        Schema::create('mail_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('message_id', 255);
            $table->string('from_email', 190);
            $table->string('from_name', 190)->nullable();
            $table->string('subject', 255)->nullable();
            $table->text('body')->nullable();               // texto, cifrado
            $table->timestamp('received_at');
            $table->uuid('reservation_id')->nullable();
            $table->uuid('customer_id')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'message_id']);
            $table->index(['tenant_id', 'property_id', 'received_at']);
            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('mail_messages');

        Schema::create('mail_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('kind', 24);
            $table->boolean('enabled')->default(true);
            $table->string('recipients', 500);              // emails separados por comas
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'kind']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('mail_alerts');
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_alerts');
        Schema::dropIfExists('mail_messages');
        Schema::dropIfExists('mail_accounts');
    }
};
