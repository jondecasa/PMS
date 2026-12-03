<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Cobros de cada reserva, uno por movimiento (cuándo, cuánto, cómo y quién),
 * para la caja diaria. Las devoluciones van en negativo. reservations.paid
 * sigue siendo la suma, para no recalcularla en cada pantalla.
 *
 * Lo cobrado antes de existir esta tabla pasa como un movimiento «Saldo
 * anterior» por reserva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('reservation_id');
            $table->decimal('amount', 12, 2);                  // negativo = devolución
            $table->string('method', 12);                      // cash | card | transfer | online | channel | other
            $table->uuid('guest_payment_id')->nullable();      // cobro con tarjeta online del que sale
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 200)->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->index(['tenant_id', 'property_id', 'paid_at']);
            $table->index(['tenant_id', 'reservation_id']);
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });
        Rls::enable('payments');

        Rls::forEachTenant(function (string $tenantId) {
            DB::table('reservations')->where('tenant_id', $tenantId)->where('paid', '>', 0)->orderBy('id')
                ->each(function ($r) use ($tenantId) {
                    DB::table('payments')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'property_id' => $r->property_id, 'reservation_id' => $r->id,
                        'amount' => $r->paid, 'method' => 'other', 'note' => 'Saldo anterior',
                        'paid_at' => $r->checked_in_at ?? $r->created_at, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                });
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
