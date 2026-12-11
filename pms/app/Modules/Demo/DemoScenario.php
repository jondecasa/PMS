<?php

namespace App\Modules\Demo;

use App\Modules\Activity\Activity;
use App\Modules\BookingEngine\Models\PromoCode;
use App\Modules\Customers\Models\Customer;
use App\Modules\GuestEmails\GuestEmails;
use App\Modules\Loyalty\Loyalty;
use App\Modules\Loyalty\Models\LoyaltyClub;
use App\Modules\Loyalty\Models\LoyaltyLevel;
use App\Modules\Mail\Models\MailMessage;
use App\Modules\Messaging\Models\ChannelMessage;
use App\Modules\Payments\Models\PaymentAccount;
use App\Modules\Products\Models\Product;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Tenancy\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    private const WIPE = ['guest_email_logs', 'whatsapp_messages', 'channel_messages', 'mail_messages', 'payments', 'guest_payments', 'charges', 'guests', 'survey_answers', 'surveys', 'cash_movements', 'cash_shifts', 'invoice_lines', 'verifactu_records', 'ticketbai_records', 'invoices', 'invoice_series', 'reservations', 'reservation_groups', 'customers', 'loyalty_levels', 'loyalty_clubs', 'housekeeping_logs', 'housekeeping_tasks', 'housekeeping_notes'];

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
        return Activity::muted(fn () => GuestEmails::muted(fn () => $this->context->run($tenant, fn () => DB::transaction(function () use ($tenant) {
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
        // Planes de tarifa antes de las reservas: una de cada tres, con desayuno.
        $this->enableBookingEngine();
        // Temporadas y tarifas de ejemplo donde no hay (antes de las reservas: así ya salen con esos precios).
        app(DemoPricing::class)->run();
        $breakfast = RatePlan::where('board', 'breakfast')->where('active', true)->pluck('id', 'property_id');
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
                    'holder_email' => Str::slug(self::GUESTS[$i % count(self::GUESTS)], '.').'@example.com',
                    'adults' => min(2, $unit->unitType->capacity),
                    // Familias con niños donde caben.
                    'children' => $unit->unitType->capacity >= 3 && $i % 4 === 1 ? min(2, $unit->unitType->capacity - 2) : 0,
                    'channel' => $channels[$i % 4],
                    'rate_plan_id' => $i % 3 === 0 ? ($breakfast[$unit->property_id] ?? null) : null,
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
            Payment::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'amount' => $r->total,
                'method' => $ota ? 'channel' : ($n % 3 === 0 ? 'cash' : 'card'),
                'paid_at' => $ota ? $r->created_at : $r->departure->copy()->setTime(10, 30 + $n % 20),
            ]);
        }

        $this->seedProducts();
        $this->seedBookingDemo();
        $this->seedMessages();

        // Fichas de cliente con ejemplos de preferencias, VIP y lista negra.
        Customer::where('name', 'Pierre Lefèvre')->update(['vip' => true, 'preferences' => 'Almohada firme. Habitación alejada del ascensor. Desayuno sin gluten.']);
        Customer::where('name', 'Sofía Puig')->update(['notes' => 'Viene por trabajo: pide factura a nombre de su empresa.']);
        Customer::where('name', 'Diego Fernández')->update(['blocked' => true, 'blocked_reason' => 'Daños en el apartamento en la última estancia.', 'blocked_at' => now()]);
        $this->seedClub();
        // El resto de pantallas con contenido: facturas, grupos, caja, limpieza, encuestas…
        app(DemoExtras::class)->run();

        return $i;
    }

    /** Club de fidelización con tres niveles; los clientes que repiten quedan en el suyo. */
    private function seedClub(): void
    {
        LoyaltyClub::create(['enabled' => true, 'name' => 'Club Amigos de '.preg_replace('/^(Grupo|Hotel) /', '', $this->context->require()->name), 'period_months' => 24, 'show_in_booking' => true,
            'description' => 'Cuantas más veces vienes, más ventajas: descuento en la web, salida tardía y detalles de bienvenida.']);
        foreach ([
            ['name' => 'Bronce', 'color' => '#b5651d', 'min_stays' => 1, 'discount_percent' => 0, 'benefits' => 'Bebida de bienvenida'],
            ['name' => 'Plata', 'color' => '#a7a9ac', 'min_stays' => 2, 'discount_percent' => 5, 'benefits' => 'Bebida de bienvenida y salida a las 12:00'],
            ['name' => 'Oro', 'color' => '#c9a227', 'min_stays' => 3, 'min_spent' => 1000, 'discount_percent' => 10, 'benefits' => 'Salida tardía a las 14:00, botella de vino y mejora de habitación si hay'],
        ] as $k => $level) {
            LoyaltyLevel::create($level + ['sort' => $k, 'match' => 'any']);
        }
        app(Loyalty::class)->recalc();
        // Un cliente VIP con el nivel fijado a mano.
        if ($vip = Customer::where('name', 'Pierre Lefèvre')->first()) {
            app(Loyalty::class)->assign($vip, LoyaltyLevel::where('name', 'Oro')->value('id'), false);
        }
    }

    /** Conversaciones de ejemplo en Mensajes: WhatsApp, Airbnb y email, alguna sin leer. */
    private function seedMessages(): void
    {
        $today = today()->toDateString();
        $wa = function (Reservation $r, string $dir, string $body, Carbon $at, ?string $kind = null, bool $read = true) {
            WhatsAppMessage::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'direction' => $dir, 'kind' => $kind, 'phone' => '34600123456',
                'body' => $body, 'status' => $dir === 'in' ? 'received' : 'read', 'read_at' => $dir === 'in' && $read ? $at : null,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        };
        $ota = function (Reservation $r, string $dir, string $body, Carbon $at, bool $read = true) {
            ChannelMessage::create([
                'property_id' => $r->property_id, 'reservation_id' => $r->id, 'booking_id' => Str::before($r->channel_booking_id, ':'),
                'external_id' => 'demo-'.Str::uuid(), 'direction' => $dir, 'body' => $body, 'status' => $dir === 'in' ? 'received' : 'sent',
                'sent_at' => $at, 'read_at' => $dir === 'out' || $read ? $at : null,
            ]);
        };
        $mail = function (Reservation $r, string $dir, string $subject, string $body, Carbon $at, bool $read = true) {
            MailMessage::create([
                'property_id' => $r->property_id, 'message_id' => 'demo-'.Str::uuid(), 'direction' => $dir,
                'from_email' => $dir === 'in' ? $r->holder_email : 'reservas@example.com', 'from_name' => $dir === 'in' ? $r->holder_name : null,
                'subject' => $subject, 'body' => $body, 'received_at' => $at, 'read_at' => $dir === 'out' || $read ? $at : null,
                'reservation_id' => $r->id, 'customer_id' => $r->customer_id,
            ]);
        };

        // En casa, de Airbnb: pregunta por la wifi (sin leer).
        if ($r = Reservation::where('channel', 'airbnb')->where('status', Reservation::CHECKED_IN)->orderBy('arrival')->first()) {
            $r->forceFill(['channel_booking_id' => 'demo-'.Str::random(10).':0'])->save();
            $ota($r, 'in', 'Hola! Ya estamos de camino, ¿a qué hora podemos hacer el check-in?', now()->subDays(2)->setTime(11, 5));
            $ota($r, 'out', '¡Hola! A partir de las 15:00. Te esperamos, cualquier cosa nos dices.', now()->subDays(2)->setTime(11, 20));
            $ota($r, 'in', 'Perfect, thanks! One more thing: what is the wifi password? It is not on the card in the room.', now()->subMinutes(40), read: false);
        }
        // Llega en unos días, reserva directa: escribe por WhatsApp (sin leer).
        if ($r = Reservation::where('channel', 'direct')->where('arrival', '>', $today)->orderBy('arrival')->first()) {
            $r->forceFill(['holder_phone' => '+34 600 123 456'])->save();
            $wa($r, 'out', 'Hola '.$r->holder_name.', tu reserva '.$r->code.' está confirmada. ¡Te esperamos!', now()->subDays(3)->setTime(18, 0), 'confirmation');
            $wa($r, 'in', 'Gracias! Una pregunta: llegaremos tarde, sobre las 22:30. ¿Hay algún problema?', now()->subMinutes(15), read: false);
        }
        // De Booking.com, llega pronto: pregunta por email por el parking.
        if ($r = Reservation::where('channel', 'booking')->where('arrival', '>', $today)->orderBy('arrival')->first()) {
            $mail($r, 'in', 'Consulta parking', "Buenos días,\n\n¿Tenéis parking o hay sitio para aparcar cerca? Vamos con una furgoneta.\n\nUn saludo,\n".$r->holder_name, now()->subHours(3), read: false);
        }
        // Ya se fue: agradece por email (leído y contestado).
        if ($r = Reservation::where('status', Reservation::CHECKED_OUT)->orderByDesc('departure')->first()) {
            $mail($r, 'in', 'Gracias por todo', "Hola,\n\nSolo queríamos daros las gracias, la casa estaba perfecta. ¡Volveremos!\n\n".$r->holder_name, now()->subDay()->setTime(20, 10));
            $mail($r, 'out', 'Re: Gracias por todo', '¡Muchas gracias a vosotros! Ha sido un placer. Os esperamos pronto.', now()->subHours(14));
        }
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
            ['Botella de cava', 'Cava brut bien frío esperándote en la habitación.', 'restauracion', '24.00', 'unit', true],
            ['Mascota', 'Tu perro es bienvenido: cama, comedero y bolsas.', 'otros', '15.00', 'night', true],
        ];
        // Venta cruzada: los que salen en la ventana «Completa tu estancia» y cuántos se pueden pedir.
        $upsell = ['Desayuno' => 1, 'Parking' => 1, 'Cuna' => 2, 'Botella de cava' => 3, 'Mascota' => 1];
        foreach (Property::all() as $p) {
            if (Product::where('property_id', $p->id)->exists()) {
                // Catálogos de antes: se completan con lo nuevo y se marcan los destacados.
                foreach ($catalog as $n => [$name, $desc, $cat, $price, $pricing, $online]) {
                    Product::firstOrCreate(['property_id' => $p->id, 'name' => $name], ['description' => $desc, 'category' => $cat, 'price' => $price, 'pricing' => $pricing, 'online' => $online, 'sort' => 10 + $n]);
                }
                foreach ($upsell as $name => $max) {
                    Product::where('property_id', $p->id)->where('name', $name)->update(['upsell' => true, 'online' => true, 'max_quantity' => $max]);
                }

                continue;
            }
            foreach ($catalog as $n => [$name, $desc, $cat, $price, $pricing, $online]) {
                Product::create([
                    'property_id' => $p->id, 'name' => $name, 'description' => $desc, 'category' => $cat,
                    'price' => $price, 'pricing' => $pricing, 'online' => $online, 'sort' => $n,
                    'meal' => ['Desayuno' => 'breakfast', 'Cena' => 'dinner'][$name] ?? null,
                    'upsell' => isset($upsell[$name]), 'max_quantity' => $upsell[$name] ?? 1,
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
        foreach (LegalEntity::all() as $entity) {
            PaymentAccount::firstOrCreate(
                ['legal_entity_id' => $entity->id, 'property_id' => null],
                ['provider' => 'stripe', 'status' => 'active', 'stripe_account_id' => 'acct_demo_'.substr($entity->id, -8), 'environment' => 'test'],
            );
        }
        Property::whereNotNull('legal_entity_id')->update(['booking_enabled' => true]);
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
        foreach (UnitType::whereNull('size_m2')->get() as $type) {
            $type->forceFill([
                'size_m2' => 10 + 8 * $type->capacity,
                'amenities' => $type->amenities ?: $amenities[$type->capacity >= 4 ? 4 : ($type->capacity >= 2 ? 2 : 1)],
            ])->save();
        }
        foreach (Property::all() as $p) {
            if (! RatePlan::where('property_id', $p->id)->exists()) {
                foreach ([
                    ['Estándar', 'none', true, 0, 0, 3, true, null],
                    ['No reembolsable', 'none', false, -10, 0, null, false, 'Precio más bajo. No se devuelve el importe si cancelas.'],
                    ['Con desayuno', 'breakfast', true, 0, 9, 7, false, 'Desayuno buffet de 8:00 a 10:30 incluido.'],
                ] as $n => [$name, $board, $refundable, $percent, $perGuest, $days, $default, $desc]) {
                    RatePlan::create([
                        'property_id' => $p->id, 'name' => $name, 'board' => $board, 'refundable' => $refundable, 'percent' => $percent,
                        'per_guest' => $perGuest, 'cancel_days' => $days, 'is_default' => $default, 'active' => true, 'online' => true, 'sort' => $n, 'description' => $desc,
                    ]);
                }
            }
            // Ficha completa para Google Hotel Ads.
            $p->forceFill(array_filter([
                'address' => $p->address ? null : 'Calle Mayor 12',
                'city' => $p->city ? null : 'Burgos',
                'postal_code' => $p->postal_code ? null : '09003',
                'latitude' => $p->latitude !== null ? null : 42.3439,
                'longitude' => $p->longitude !== null ? null : -3.6969,
                'description' => $p->description ? null : $p->name.' es un alojamiento con encanto a un paso del casco histórico, con habitaciones amplias, desayuno casero y aparcamiento cercano.',
                'booking_terms' => $p->booking_terms ? null : 'Entrada a partir de las 15:00 y salida hasta las 11:00. Cancelación gratuita hasta 3 días antes de la llegada en la tarifa estándar.',
            ], fn ($v) => $v !== null))->save();
            if (! $p->booking_design) {
                $p->forceFill(['booking_design' => [
                    'subtitle' => 'Descanso y buena mesa a un paso de todo',
                    'phone' => '+34 947 000 000',
                    'email' => 'reservas@example.com',
                ]])->save();
            }
            PromoCode::firstOrCreate(
                ['property_id' => $p->id, 'code' => 'BIENVENIDA'],
                ['percent' => 10, 'min_nights' => 2, 'active' => true],
            );
        }
    }
}
