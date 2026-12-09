<?php

namespace App\Modules\Demo;

use App\Modules\Products\Models\Product;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Escenario de demostración: reservas repartidas alrededor de hoy (dos días
 * atrás y tres semanas adelante), con estados coherentes con las fechas.
 *
 * regenerate() borra la operativa de una cuenta DEMO y la vuelve a montar con
 * las fechas de hoy. Conserva la configuración: sociedades, alojamientos,
 * tipologías, unidades, equipo y cuentas de cobro.
 */
class DemoScenario
{
    public const GUESTS = ['Marta Gil', 'Andrés Vidal', 'Lucía Martín', 'Pierre Lefèvre', 'Emma Schneider', 'Carmen Ruiz', 'John Miller', 'Sofía Puig', 'Giulia Romano', 'Diego Fernández'];

    /** Tablas de operativa, en orden de borrado (hijas antes que padres). */
    private const WIPE = ['guest_email_logs', 'whatsapp_messages', 'payments', 'guest_payments', 'charges', 'guests', 'invoice_lines', 'verifactu_records', 'ticketbai_records', 'invoices', 'invoice_series', 'reservations', 'reservation_groups', 'customers', 'housekeeping_logs', 'housekeeping_tasks', 'housekeeping_notes'];

    public function __construct(private CreateReservation $create, private TenantContext $context) {}

    public static function allowed(?Tenant $tenant): bool
    {
        return $tenant !== null && config('demo.enabled') && in_array($tenant->slug, config('demo.tenants'), true);
    }

    /** @return int reservas creadas */
    public function regenerate(Tenant $tenant): int
    {
        if (! self::allowed($tenant)) {
            throw new RuntimeException("La cuenta {$tenant->slug} no es de demostración: no se regenera.");
        }

        // Sin emails automáticos a los huéspedes de mentira.
        // Ni el registro de actividad: son cientos de reservas de mentira.
        return \App\Modules\Activity\Activity::muted(fn () => \App\Modules\GuestEmails\GuestEmails::muted(fn () => $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant) {
            foreach (self::WIPE as $table) {
                // Con el cliente activo y filtrando por él: aunque falle RLS, solo toca esta cuenta.
                DB::table($table)->where('tenant_id', $tenant->id)->delete();
            }
            Unit::query()->update(['housekeeping_status' => 'clean']);

            return $this->populate();
        }))));
    }

    /** Crea las reservas de demo en las unidades disponibles. Requiere cliente activo. */
    public function populate(): int
    {
        $units = Unit::with('unitType')->bookable()->orderBy('property_id')->orderBy('sort')->get();
        $channels = ['direct', 'booking', 'airbnb', 'expedia'];
        $i = 0;
        foreach ($units as $unit) {
            $day = -2 + ($i % 3);
            while ($day < 21) {
                $nights = 1 + (($i * 7) % 4);
                $this->create->handle([
                    'unit_id' => $unit->id,
                    'arrival' => today()->addDays($day)->toDateString(),
                    'departure' => today()->addDays($day + $nights)->toDateString(),
                    'holder_name' => self::GUESTS[$i % count(self::GUESTS)],
                    // Email de mentira (example.com no recibe correo): así cada huésped repite y tiene historial.
                    'holder_email' => \Illuminate\Support\Str::slug(self::GUESTS[$i % count(self::GUESTS)], '.').'@example.com',
                    'adults' => min(2, $unit->unitType->capacity),
                    'channel' => $channels[$i % 4],
                ]);
                $day += $nights + 1 + ($i % 3);
                $i++;
            }
        }

        // Estado coherente con las fechas: lo pasado ya salió, lo que empezó está en casa.
        $today = today()->toDateString();
        Reservation::where('departure', '<', $today)->update(['status' => Reservation::CHECKED_OUT, 'ses_status' => 'sent']);
        Reservation::where('arrival', '<', $today)->where('departure', '>=', $today)
            ->update(['status' => Reservation::CHECKED_IN, 'ses_status' => 'sent', 'ses_reference' => 'SES-DEMO', 'checked_in_at' => now()->subDay()]);
        // Pagadas: las ya terminadas (con tarjeta o en efectivo al salir) y las de OTA
        // que cobra el canal (Airbnb, Expedia). Cada una con su cobro en la caja.
        $paid = Reservation::where(fn ($q) => $q->where('departure', '<', $today)->orWhereIn('channel', ['airbnb', 'expedia']))->get();
        foreach ($paid as $n => $r) {
            $ota = in_array($r->channel, ['airbnb', 'expedia'], true);
            $r->forceFill(['paid' => $r->total])->save();
            \App\Modules\Reservations\Models\Payment::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'amount' => $r->total,
                'method' => $ota ? 'channel' : ($n % 3 === 0 ? 'cash' : 'card'),
                'paid_at' => $ota ? $r->created_at : $r->departure->copy()->setTime(10, 30 + $n % 20),
            ]);
        }

        $this->seedProducts();
        $this->enableBookingEngine();
        $this->seedBookingDemo();

        // Fichas de cliente con ejemplos de preferencias, VIP y lista negra.
        \App\Modules\Customers\Models\Customer::where('name', 'Pierre Lefèvre')->update(['vip' => true, 'preferences' => 'Almohada firme. Habitación alejada del ascensor. Desayuno sin gluten.']);
        \App\Modules\Customers\Models\Customer::where('name', 'Sofía Puig')->update(['notes' => 'Viene por trabajo: pide factura a nombre de su empresa.']);
        \App\Modules\Customers\Models\Customer::where('name', 'Diego Fernández')->update(['blocked' => true, 'blocked_reason' => 'Daños en el apartamento en la última estancia.', 'blocked_at' => now()]);

        return $i;
    }

    /** Catálogo de ejemplo en los alojamientos que aún no tienen productos. */
    private function seedProducts(): void
    {
        $catalog = [
            ['Desayuno', 'Buffet de 8:00 a 10:30.', 'restauracion', '9.00', 'person_night', true],
            ['Parking', 'Plaza cubierta junto al alojamiento.', 'parking', '12.00', 'night', true],
            ['Cuna', 'Para bebés de hasta 2 años, con ropa de cuna.', 'otros', '10.00', 'unit', true],
            ['Salida tardía (14:00)', 'Deja la habitación hasta las 14:00, según disponibilidad.', 'otros', '25.00', 'unit', true],
            ['Cena', null, 'restauracion', '22.00', 'unit', false],
            ['Minibar', null, 'minibar', '4.50', 'unit', false],
            ['Lavandería', null, 'lavanderia', '8.00', 'unit', false],
        ];
        foreach (Property::all() as $p) {
            if (Product::where('property_id', $p->id)->exists()) {
                continue;
            }
            foreach ($catalog as $n => [$name, $desc, $cat, $price, $pricing, $online]) {
                Product::create([
                    'property_id' => $p->id, 'name' => $name, 'description' => $desc, 'category' => $cat,
                    'price' => $price, 'pricing' => $pricing, 'online' => $online, 'sort' => $n,
                ]);
            }
        }
    }

    /**
     * Motor de reservas listo para enseñar: cuenta de cobro simulada en cada
     * sociedad (solo si no hay Stripe de verdad configurado) y la página de
     * reservas activa en cada alojamiento.
     */
    private function enableBookingEngine(): void
    {
        if (config('services.stripe.secret')) {
            return;
        }
        foreach (\App\Modules\Properties\Models\LegalEntity::all() as $entity) {
            \App\Modules\Payments\Models\PaymentAccount::firstOrCreate(
                ['legal_entity_id' => $entity->id, 'property_id' => null],
                ['provider' => 'stripe', 'status' => 'active', 'stripe_account_id' => 'acct_demo_'.substr($entity->id, -8), 'environment' => 'test'],
            );
        }
        \App\Modules\Properties\Models\Property::whereNotNull('legal_entity_id')->update(['booking_enabled' => true]);
    }

    /**
     * Motor de reservas con contenido para enseñar: m² y servicios en las
     * tipologías, tarifas con su cancelación, textos de portada y un código
     * promocional. Solo rellena lo que falta: no pisa lo configurado.
     */
    private function seedBookingDemo(): void
    {
        $amenities = [
            1 => ['wifi', 'ac', 'heating', 'tv', 'shower', 'non_smoking'],
            2 => ['wifi', 'ac', 'heating', 'tv', 'bathtub', 'minibar', 'safe', 'non_smoking'],
            4 => ['wifi', 'ac', 'heating', 'tv', 'kitchen', 'coffee', 'terrace', 'non_smoking'],
        ];
        foreach (\App\Modules\Properties\Models\UnitType::whereNull('size_m2')->get() as $type) {
            $type->forceFill([
                'size_m2' => 10 + 8 * $type->capacity,
                'amenities' => $type->amenities ?: $amenities[$type->capacity >= 4 ? 4 : ($type->capacity >= 2 ? 2 : 1)],
            ])->save();
        }
        foreach (Property::all() as $p) {
            if (! \App\Modules\Rates\Models\RatePlan::where('property_id', $p->id)->exists()) {
                foreach ([
                    ['Estándar', 'none', true, 0, 0, 3, true, null],
                    ['No reembolsable', 'none', false, -10, 0, null, false, 'Precio más bajo. No se devuelve el importe si cancelas.'],
                    ['Con desayuno', 'breakfast', true, 0, 9, 7, false, 'Desayuno buffet de 8:00 a 10:30 incluido.'],
                ] as $n => [$name, $board, $refundable, $percent, $perGuest, $days, $default, $desc]) {
                    \App\Modules\Rates\Models\RatePlan::create([
                        'property_id' => $p->id, 'name' => $name, 'board' => $board, 'refundable' => $refundable, 'percent' => $percent,
                        'per_guest' => $perGuest, 'cancel_days' => $days, 'is_default' => $default, 'active' => true, 'online' => true, 'sort' => $n, 'description' => $desc,
                    ]);
                }
            }
            if (! $p->booking_design) {
                $p->forceFill(['booking_design' => [
                    'subtitle' => 'Descanso y buena mesa a un paso de todo',
                    'phone' => '+34 947 000 000',
                    'email' => 'reservas@example.com',
                ]])->save();
            }
            \App\Modules\BookingEngine\Models\PromoCode::firstOrCreate(
                ['property_id' => $p->id, 'code' => 'BIENVENIDA'],
                ['percent' => 10, 'min_nights' => 2, 'active' => true],
            );
        }
    }
}
