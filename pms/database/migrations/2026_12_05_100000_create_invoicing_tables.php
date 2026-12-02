<?php

use App\Tenancy\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturación con Verifactu (RD 1007/2023, Orden HAC/1177/2024).
 *
 * - Series por sociedad fiscal y año, numeración correlativa sin huecos.
 * - Facturas y líneas inmutables una vez emitidas (se corrigen con
 *   rectificativas; los errores de emisión se anulan con registro).
 * - Registros de facturación (alta / anulación) encadenados por huella
 *   SHA-256 por sociedad (obligado tributario). Nunca se modifican ni borran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_series', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('legal_entity_id');
            $table->string('code', 10);                  // F (completas), S (simplificadas), R (rectificativas)
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['legal_entity_id', 'code', 'year']);
            $table->foreign(['tenant_id', 'legal_entity_id'])->references(['tenant_id', 'id'])->on('legal_entities');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('legal_entity_id');
            $table->uuid('property_id');
            $table->uuid('reservation_id')->nullable();
            $table->uuid('series_id');
            $table->string('number', 40);                // NumSerieFactura, p. ej. F2026-000001
            $table->string('type', 2);                   // F1 completa, F2 simplificada, R4/R5 rectificativas
            $table->uuid('rectified_invoice_id')->nullable();
            $table->string('rectification_reason', 200)->nullable();
            $table->date('issue_date');
            $table->string('customer_name')->nullable();
            $table->string('customer_tax_id', 20)->nullable();
            $table->string('customer_address')->nullable();
            $table->string('customer_country', 2)->nullable();
            $table->string('description', 500);
            $table->decimal('base_total', 12, 2);
            $table->decimal('vat_total', 12, 2);
            $table->decimal('total', 12, 2);
            $table->string('status', 12)->default('issued'); // issued | rectified | voided
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['legal_entity_id', 'number']);
            $table->index(['tenant_id', 'issue_date']);
            $table->foreign(['tenant_id', 'legal_entity_id'])->references(['tenant_id', 'id'])->on('legal_entities');
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties');
            $table->foreign(['tenant_id', 'reservation_id'])->references(['tenant_id', 'id'])->on('reservations');
            $table->foreign(['tenant_id', 'series_id'])->references(['tenant_id', 'id'])->on('invoice_series');
            $table->foreign(['tenant_id', 'rectified_invoice_id'])->references(['tenant_id', 'id'])->on('invoices');
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('invoice_id');
            $table->string('description', 200);
            $table->decimal('quantity', 8, 2);
            $table->decimal('unit_price', 12, 2);        // IVA incluido
            $table->decimal('amount', 12, 2);            // IVA incluido
            $table->decimal('vat_rate', 5, 2);
            $table->decimal('base', 12, 2);
            $table->decimal('vat', 12, 2);
            $table->unsignedSmallInteger('position');

            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->cascadeOnDelete();
        });

        Schema::create('verifactu_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('legal_entity_id');
            $table->uuid('invoice_id');
            $table->string('kind', 10);                  // alta | anulacion
            $table->unsignedInteger('sequence');         // posición en la cadena de la sociedad
            $table->uuid('previous_record_id')->nullable();
            $table->string('previous_hash', 64)->nullable();
            $table->string('hash', 64);
            $table->string('generated_at', 32);          // FechaHoraHusoGenRegistro tal cual entra en la huella
            $table->text('hash_input');                  // cadena exacta de la que sale la huella (auditoría)
            $table->longText('xml');                     // registro a remitir a la AEAT
            $table->string('status', 12)->default('pending'); // pending | sent | accepted | rejected
            $table->string('aeat_csv', 40)->nullable();
            $table->text('aeat_response')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['legal_entity_id', 'sequence']);
            $table->foreign(['tenant_id', 'legal_entity_id'])->references(['tenant_id', 'id'])->on('legal_entities');
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices');
        });

        Schema::table('reservations', function (Blueprint $table) {
            // Factura vigente de la reserva (null si no hay o se rectificó).
            $table->uuid('invoice_id')->nullable();
        });

        foreach (['invoice_series', 'invoices', 'invoice_lines', 'verifactu_records'] as $t) {
            Rls::enable($t);
        }
    }

    public function down(): void
    {
        Schema::table('reservations', fn (Blueprint $table) => $table->dropColumn('invoice_id'));
        foreach (['verifactu_records', 'invoice_lines', 'invoices', 'invoice_series'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
