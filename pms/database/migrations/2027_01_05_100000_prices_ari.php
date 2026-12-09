<?php

use App\Tenancy\Database\Rls;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Precios (modelo ARI):
 * - price_seasons: temporadas de un alojamiento (nombre y color).
 * - price_season_days: qué temporada tiene cada día (una como mucho), pintadas en el calendario.
 * - tariff_prices: precio por noche de cada tipología en cada temporada, en la
 *   tarifa base o en la propia de un canal, con suplemento por adulto o niño extra.
 * - channel_tariffs: cada canal (motor de reservas, Booking.com…) enlazado a la
 *   base con un % o con precios propios, y su comisión.
 * - unit_costs: costes de cada estancia (limpieza, lavandería…) con su IVA.
 * - channel_mappings.tariff: qué tarifa lleva cada rate plan de Channex.
 *
 * Las temporadas antiguas (rate_seasons) se quedan solo con sus restricciones:
 * sus precios pasan a las temporadas nuevas.
 */
return new class extends Migration
{
    private const COLORS = ['#3b82f6', '#22a06b', '#e0a400', '#e5603b', '#9b59b6', '#14a3a3', '#d6457f', '#6b7280'];

    public function up(): void
    {
        Schema::create('price_seasons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('name', 60);
            $table->string('color', 7);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'property_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('price_seasons');

        Schema::create('price_season_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->date('date');
            $table->uuid('price_season_id');

            $table->unique(['tenant_id', 'property_id', 'date']); // una temporada por día
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'price_season_id'])->references(['tenant_id', 'id'])->on('price_seasons')->cascadeOnDelete();
        });
        Rls::enable('price_season_days');

        Schema::create('tariff_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('tariff', 12);                         // base | web | booking | airbnb | expedia | other
            $table->uuid('price_season_id');
            $table->uuid('unit_type_id');
            $table->decimal('price', 10, 2)->nullable();          // por noche; vacío = el de la base (o el de la tipología)
            $table->decimal('extra_adult', 8, 2)->nullable();     // vacío = el de la tipología
            $table->decimal('extra_child', 8, 2)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'tariff', 'price_season_id', 'unit_type_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'price_season_id'])->references(['tenant_id', 'id'])->on('price_seasons')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'unit_type_id'])->references(['tenant_id', 'id'])->on('unit_types')->cascadeOnDelete();
        });
        Rls::enable('tariff_prices');

        Schema::create('channel_tariffs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->string('channel', 12);
            $table->decimal('percent', 6, 2)->default(0);            // recargo sobre la base (o sobre lo que no tenga precio propio)
            $table->boolean('own_prices')->default(false);
            $table->decimal('commission_percent', 5, 2)->default(0); // lo que se queda el canal
            $table->timestamps();

            $table->unique(['tenant_id', 'property_id', 'channel']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
        });
        Rls::enable('channel_tariffs');

        Schema::create('unit_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            Rls::column($table);
            $table->uuid('property_id');
            $table->uuid('unit_type_id')->nullable();              // null = todas las tipologías
            $table->string('name', 80);
            $table->decimal('amount', 8, 2);                       // sin IVA
            $table->decimal('vat_percent', 5, 2)->default(0);
            $table->string('per', 12)->default('stay');            // stay | night | guest_night
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'property_id']);
            $table->foreign(['tenant_id', 'property_id'])->references(['tenant_id', 'id'])->on('properties')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'unit_type_id'])->references(['tenant_id', 'id'])->on('unit_types')->cascadeOnDelete();
        });
        Rls::enable('unit_costs');

        Schema::table('channel_mappings', function (Blueprint $table) {
            $table->string('tariff', 12)->default('base');
        });

        Rls::forEachTenant(fn (string $tenantId) => $this->moveSeasonPrices($tenantId));
    }

    /**
     * Las temporadas con precio pasan a ser temporadas pintadas: cada día, la
     * que mandaba (la más corta); su precio fijo, o su % sobre la base de cada
     * tipología, pasa a la tarifa base. Las que solo tenían precio se borran;
     * las que tienen restricciones se quedan sin precio.
     */
    private function moveSeasonPrices(string $tenantId): void
    {
        $old = DB::table('rate_seasons')->where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->whereNotNull('price')->orWhereNotNull('percent'))->get();
        if ($old->isEmpty()) {
            return;
        }
        $now = now();
        foreach ($old->groupBy('property_id') as $propertyId => $seasons) {
            $types = DB::table('units')->join('unit_types', 'unit_types.id', '=', 'units.unit_type_id')
                ->where('units.property_id', $propertyId)->select('unit_types.id', 'unit_types.base_rate')->distinct()->get();
            $ids = [];
            foreach ($seasons->values() as $i => $s) {
                $ids[$s->id] = (string) Str::uuid();
                DB::table('price_seasons')->insert([
                    'id' => $ids[$s->id], 'tenant_id' => $tenantId, 'property_id' => $propertyId, 'name' => $s->name,
                    'color' => self::COLORS[$i % count(self::COLORS)], 'sort' => $i, 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($types as $type) {
                    if ($s->unit_type_id && $s->unit_type_id !== $type->id) {
                        continue;
                    }
                    $price = $s->price !== null ? (float) $s->price : (float) $type->base_rate * (1 + (float) $s->percent / 100);
                    DB::table('tariff_prices')->insert([
                        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'property_id' => $propertyId, 'tariff' => 'base',
                        'price_season_id' => $ids[$s->id], 'unit_type_id' => $type->id, 'price' => number_format(round($price, 2), 2, '.', ''),
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            // Un día, una temporada: la más corta de las que lo cubren.
            $days = [];
            foreach ($seasons->sortByDesc(fn ($s) => CarbonImmutable::parse($s->starts_on)->diffInDays(CarbonImmutable::parse($s->ends_on))) as $s) {
                for ($d = CarbonImmutable::parse($s->starts_on); $d->lte(CarbonImmutable::parse($s->ends_on)); $d = $d->addDay()) {
                    $days[$d->toDateString()] = $ids[$s->id];
                }
            }
            foreach (array_chunk($days, 500, true) as $chunk) {
                DB::table('price_season_days')->insert(array_map(fn ($date, $season) => [
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'property_id' => $propertyId, 'date' => $date, 'price_season_id' => $season,
                ], array_keys($chunk), $chunk));
            }
        }

        $ids = $old->pluck('id');
        DB::table('rate_seasons')->whereIn('id', $ids)->whereNull('min_stay')->where('closed_to_arrival', false)->where('closed_to_departure', false)->delete();
        DB::table('rate_seasons')->whereIn('id', $ids)->update(['price' => null, 'percent' => null]);
    }

    public function down(): void
    {
        Schema::table('channel_mappings', fn (Blueprint $table) => $table->dropColumn('tariff'));
        Schema::dropIfExists('unit_costs');
        Schema::dropIfExists('channel_tariffs');
        Schema::dropIfExists('tariff_prices');
        Schema::dropIfExists('price_season_days');
        Schema::dropIfExists('price_seasons');
    }
};
