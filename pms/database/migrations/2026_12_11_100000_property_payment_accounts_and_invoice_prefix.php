<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Por alojamiento:
 * - Cuenta de cobro propia (Stripe o Redsys) opcional; si no tiene, cobra en
 *   la de su sociedad.
 * - Serie de facturas propia con un prefijo (PAJ-S2026-000001). La cadena
 *   Verifactu sigue siendo por sociedad (NIF), como exige la AEAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('invoice_prefix', 8)->nullable();
        });

        Schema::table('invoice_series', function (Blueprint $table) {
            $table->string('prefix', 8)->default('');
            $table->dropUnique(['legal_entity_id', 'code', 'year']);
        });
        Schema::table('invoice_series', function (Blueprint $table) {
            $table->unique(['legal_entity_id', 'prefix', 'code', 'year']);
        });

        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->uuid('property_id')->nullable();
            $table->dropUnique(['legal_entity_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties');
        });
        // Una cuenta por sociedad (la general) y, como mucho, una propia por alojamiento.
        DB::statement('CREATE UNIQUE INDEX payment_accounts_entity_default_unique ON payment_accounts (legal_entity_id) WHERE property_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX payment_accounts_property_unique ON payment_accounts (property_id) WHERE property_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX payment_accounts_property_unique');
        DB::statement('DROP INDEX payment_accounts_entity_default_unique');
        DB::table('payment_accounts')->whereNotNull('property_id')->whereNotExists(
            fn ($q) => $q->from('guest_payments')->whereColumn('guest_payments.payment_account_id', 'payment_accounts.id')
        )->delete();
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'property_id']);
        });
        Schema::table('payment_accounts', function (Blueprint $table) {
            $table->dropColumn('property_id');
            $table->unique('legal_entity_id');
        });

        Schema::table('invoice_series', function (Blueprint $table) {
            $table->dropUnique(['legal_entity_id', 'prefix', 'code', 'year']);
        });
        Schema::table('invoice_series', function (Blueprint $table) {
            $table->dropColumn('prefix');
            $table->unique(['legal_entity_id', 'code', 'year']);
        });

        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn('invoice_prefix'));
    }
};
