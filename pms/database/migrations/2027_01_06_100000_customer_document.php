<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\Reservations\Models\Guest;
use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documento del cliente (DNI, NIE o pasaporte): el del titular la última vez
 * que se registraron los huéspedes de una de sus reservas. El número va
 * cifrado con la clave del cliente, como en los huéspedes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('document_type', 12)->nullable();
            $table->text('document_number')->nullable();
        });

        Rls::forEachTenant(fn () => $this->backfill());
    }

    /** Los ya registrados: el titular más reciente de cada cliente (con el cliente activo). */
    private function backfill(): void
    {
        Guest::query()->where('is_holder', true)
            ->join('reservations', 'reservations.id', '=', 'guests.reservation_id')
            ->whereNotNull('reservations.customer_id')
            ->orderBy('guests.created_at')
            ->select('guests.*', 'reservations.customer_id as owner_id')
            ->get()
            ->filter(fn (Guest $g) => filled($g->document_number))
            ->keyBy('owner_id')
            ->each(fn (Guest $g, string $customerId) => Customer::whereKey($customerId)->first()
                ?->forceFill(['document_type' => $g->document_type, 'document_number' => $g->document_number])->save());
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['document_type', 'document_number']));
    }
};
