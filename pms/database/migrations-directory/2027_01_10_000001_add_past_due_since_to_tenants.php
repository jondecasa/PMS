<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Desde cuándo un cliente no paga: un mes de gracia con aviso y, después,
 * bloqueo de reservas nuevas y de movimientos (App\Modules\Billing\BillingStanding).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('past_due_since')->nullable();
        });

        // Los que ya estaban en impago empiezan hoy su mes de gracia.
        DB::table('tenants')->where('billing_status', 'past_due')->update(['past_due_since' => now()]);
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('past_due_since'));
    }
};
