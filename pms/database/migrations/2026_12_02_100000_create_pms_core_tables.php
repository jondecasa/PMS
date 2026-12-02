<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Núcleo del PMS: alojamientos, tipologías, unidades, reservas y huéspedes.
 *
 * Tres barreras de aislamiento en cada tabla:
 *  1. tenant_id obligatorio y filtrado por Eloquent (BelongsToTenant).
 *  2. Claves foráneas compuestas (tenant_id, id): una reserva no puede
 *     apuntar a una unidad de otro cliente ni por error de código.
 *  3. RLS en PostgreSQL.
 */
return new class extends Migration
{
    private const TABLES = ['properties', 'unit_types', 'units', 'reservations', 'guests'];

    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->string('name');
            $table->string('legal_name')->nullable();
            $table->string('tax_id', 20)->nullable();             // NIF/CIF
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('province')->nullable();
            $table->string('country', 2)->default('ES');
            $table->string('timezone', 40)->default('Europe/Madrid');
            $table->string('currency', 3)->default('EUR');
            $table->string('ses_establishment_code', 20)->nullable(); // código en SES.Hospedajes
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('unit_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('name');
            $table->unsignedSmallInteger('capacity');
            $table->decimal('base_rate', 10, 2);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_type_id');
            $table->string('name');
            $table->string('housekeeping_status', 16)->default('clean'); // clean | dirty | inspect
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'unit_type_id'])->references(['tenant_id', 'id'])->on('unit_types');
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_id');
            $table->string('code', 20);
            $table->date('arrival');
            $table->date('departure');                    // día de salida (no se duerme)
            $table->string('status', 16)->default('confirmed'); // confirmed | checked_in | checked_out | cancelled | no_show
            $table->string('channel', 16)->default('direct');   // direct | booking | airbnb | expedia
            $table->string('channel_ref')->nullable();
            $table->string('holder_name');
            $table->string('holder_email')->nullable();
            $table->string('holder_phone', 32)->nullable();
            $table->unsignedSmallInteger('adults')->default(2);
            $table->unsignedSmallInteger('children')->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->decimal('paid', 10, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'arrival', 'departure']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties');
            $table->foreign(['tenant_id', 'unit_id'])->references(['tenant_id', 'id'])->on('units');
        });

        Schema::create('guests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('reservation_id');
            $table->boolean('is_holder')->default(false);
            $table->string('first_name');
            $table->string('last_name');
            $table->string('document_type', 12);          // DNI | NIE | PASAPORTE
            $table->text('document_number');              // cifrado con la clave del cliente
            $table->text('birth_date');                   // cifrado
            $table->date('document_issued_at')->nullable();
            $table->string('nationality', 2);             // ISO 3166-1
            $table->string('sex', 1)->nullable();
            $table->timestamps();

            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations')->cascadeOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            // Imposible solapar dos reservas activas en la misma unidad, ni con
            // dos recepcionistas guardando a la vez.
            DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
            DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_no_overlap
                EXCLUDE USING gist (unit_id WITH =, daterange(arrival, departure) WITH &&)
                WHERE (status IN ('confirmed', 'checked_in'))");
        }

        foreach (self::TABLES as $t) {
            Rls::enable($t);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $t) {
            Schema::dropIfExists($t);
        }
    }
};
