<?php

use App\Modules\Properties\Models\Property;
use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Motor de reservas propio: cada alojamiento tiene su página pública
 * ({cliente}/booking-{slug}), que se activa y se configura en Configuración.
 *
 * Una reserva web nace «pendiente de pago» y ocupa la unidad mientras el
 * huésped paga. Si no paga a tiempo, se cancela sola.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('booking_slug', 80)->nullable();
            $table->boolean('booking_enabled')->default(false);
            $table->unsignedTinyInteger('booking_deposit_percent')->default(100); // % del total que se paga al reservar
            $table->text('booking_terms')->nullable();                            // condiciones que acepta el huésped
            $table->unique(['tenant_id', 'booking_slug']);
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->timestamp('hold_expires_at')->nullable(); // pendiente de pago: hasta cuándo se guarda la unidad
        });

        Rls::forEachTenant(function (string $tenantId) {
            DB::table('properties')->where('tenant_id', $tenantId)->orderBy('created_at')->get(['id', 'name'])->each(function ($p) use ($tenantId) {
                DB::table('properties')->where('id', $p->id)->update(['booking_slug' => Property::uniqueBookingSlug($p->name, $tenantId)]);
            });
        });

        if (DB::getDriverName() === 'pgsql') {
            // La reserva pendiente de pago también ocupa la unidad.
            DB::statement('ALTER TABLE reservations DROP CONSTRAINT reservations_no_overlap');
            DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_no_overlap
                EXCLUDE USING gist (unit_id WITH =, daterange(arrival, departure) WITH &&)
                WHERE (status IN ('pending', 'confirmed', 'checked_in'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE reservations DROP CONSTRAINT reservations_no_overlap');
            DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_no_overlap
                EXCLUDE USING gist (unit_id WITH =, daterange(arrival, departure) WITH &&)
                WHERE (status IN ('confirmed', 'checked_in'))");
        }
        Schema::table('reservations', fn (Blueprint $t) => $t->dropColumn('hold_expires_at'));
        Schema::table('properties', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'booking_slug']);
            $table->dropColumn(['booking_slug', 'booking_enabled', 'booking_deposit_percent', 'booking_terms']);
        });
    }
};
