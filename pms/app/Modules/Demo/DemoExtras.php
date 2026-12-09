<?php

namespace App\Modules\Demo;

use App\Models\User;
use App\Modules\Access\Roles;
use App\Modules\Cash\CashDrawer;
use App\Modules\Groups\Groups;
use App\Modules\GuestEmails\Models\GuestEmailLog;
use App\Modules\Housekeeping\Housekeeping;
use App\Modules\Housekeeping\Models\HousekeepingNote;
use App\Modules\Housekeeping\Models\HousekeepingTask;
use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\InvoicingError;
use App\Modules\Payments\GuestPayments;
use App\Modules\Products\Models\Product;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Photos\UnitPhotos;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Actions\Folio;
use App\Modules\Reservations\Actions\FrontDesk;
use App\Modules\Reservations\Actions\OnlineCheckin;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Surveys;
use App\Tenancy\Support\TenantStorage;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Lo que completa la demo después de las reservas: que se vea cada pantalla
 * con contenido. Estados de todo tipo (sale hoy, llega hoy, pendiente de pago,
 * cancelada, no presentado), huéspedes registrados, check-in online, cargos,
 * facturas y una rectificativa, un grupo, fianza y enlace de pago, caja abierta
 * y cerrada, parte de limpieza, encuestas contestadas, emails enviados y fotos.
 */
class DemoExtras
{
    private const FIRST = ['Marta', 'Andrés', 'Lucía', 'Pierre', 'Emma', 'Carmen', 'John', 'Sofía', 'Giulia', 'Diego', 'Laura', 'Pablo'];

    private const NATIONALITY = ['Pierre' => 'FR', 'Emma' => 'DE', 'John' => 'GB', 'Giulia' => 'IT'];

    private ?User $owner;

    public function __construct(
        private FrontDesk $desk, private Folio $folio, private Invoicing $invoicing, private Groups $groups,
        private GuestPayments $payments, private CashDrawer $cash, private Housekeeping $housekeeping,
        private Surveys $surveys, private OnlineCheckin $online, private UnitPhotos $photos, private CreateReservation $create,
    ) {}

    public function run(): void
    {
        $this->owner = User::where('role', 'propietario')->orderBy('id')->first() ?? User::orderBy('id')->first();
        $this->team();
        $this->statuses();
        $this->guests();
        $this->charges();
        $this->invoices();
        $this->group();
        $this->cardPayments();
        $this->cashShifts();
        $this->housekeepingReport();
        $this->surveysAnswered();
        $this->emailLog();
        $this->settings();
        $this->photos();
    }

    /** Un usuario de cada perfil (gerente, recepción, limpieza…), para verlos con el desplegable de la demo. */
    private function team(): void
    {
        $slug = app(TenantContext::class)->require()->slug;
        foreach (Roles::ROLES as $role => $def) {
            if (! User::where('role', $role)->exists()) {
                User::create(['name' => __($def['label']).' (demo)', 'email' => "demo-{$role}@{$slug}.test", 'password' => 'password', 'role' => $role, 'all_properties' => true]);
            }
        }
    }

    /** Pendiente de pago (web), cancelada, no presentado y salida ya hecha hoy. */
    private function statuses(): void
    {
        $today = today()->toDateString();
        if ($r = Reservation::where('status', Reservation::CONFIRMED)->where('arrival', '>', today()->addDays(5)->toDateString())->where('channel', 'direct')->orderBy('arrival')->first()) {
            $this->desk->cancel($r);
        }
        // Salidas de hoy (una ya hecha, otras pendientes) y un no presentado de hace unos días, en los huecos libres.
        $units = Unit::bookable()->with('unitType')->orderBy('property_id')->orderBy('sort')->get();
        foreach ([
            ['Nuria Castillo', -5, -3, Reservation::NO_SHOW, 'booking'],
            ['Laura Sánchez', -2, 0, Reservation::CHECKED_IN, 'direct'],
            ['Pablo Ortega', -2, 0, Reservation::CHECKED_IN, 'booking'],
            ['Hugo Navarro', -2, 0, Reservation::CHECKED_IN, 'direct'],
        ] as [$name, $from, $to, $status, $channel]) {
            [$arrival, $departure] = [today()->addDays($from)->toDateString(), today()->addDays($to)->toDateString()];
            $u = $units->first(function (Unit $u) use ($arrival, $departure) {
                try {
                    $this->create->assertFree($u, $arrival, $departure);

                    return true;
                } catch (\Throwable) {
                    return false;
                }
            });
            if (! $u) {
                continue;
            }
            $r = $this->create->handle([
                'unit_id' => $u->id, 'arrival' => $arrival, 'departure' => $departure, 'channel' => $channel,
                'holder_name' => $name, 'holder_email' => Str::slug($name, '.').'@example.com', 'adults' => min(2, $u->unitType->capacity),
            ]);
            $r->forceFill($status === Reservation::CHECKED_IN
                ? ['status' => $status, 'ses_status' => 'sent', 'ses_reference' => 'SES-DEMO', 'checked_in_at' => now()->subDays(2)->setTime(17, 0)]
                : ['status' => $status])->save();
        }
        // Una reserva web reciente, esperando el pago (se libera sola si no paga).
        if ($r = Reservation::where('status', Reservation::CONFIRMED)->where('arrival', '>', today()->addDays(8)->toDateString())->where('channel', 'direct')->orderBy('arrival')->first()) {
            $r->forceFill(['channel' => 'web', 'status' => Reservation::PENDING, 'hold_expires_at' => now()->addMinutes(25)])->save();
            $this->payments->createLink($r, $r->total, 'charge', null);
        }
        // De las que salen hoy, la primera ya se fue (unidad por limpiar).
        if ($r = Reservation::where('status', Reservation::CHECKED_IN)->where('departure', $today)->orderBy('id')->first()) {
            $r->forceFill(['status' => Reservation::CHECKED_OUT, 'checked_out_at' => now()->setTime(10, 15)])->save();
        }
    }

    /** Huéspedes registrados (con documento) en las estancias en curso y terminadas; un check-in online hecho. */
    private function guests(): void
    {
        $n = 0;
        foreach (Reservation::whereIn('status', [Reservation::CHECKED_IN, Reservation::CHECKED_OUT])->orderBy('arrival')->get() as $r) {
            $this->desk->storeGuests($r, $this->fakeGuests($r, $n));
            $n += $r->adults + $r->children;
        }
        // Llega hoy y ya hizo el check-in online.
        if ($r = Reservation::where('status', Reservation::CONFIRMED)->where('arrival', today()->toDateString())->orderBy('id')->first()) {
            $this->online->complete($r, $this->fakeGuests($r, $n), '18:30');
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function fakeGuests(Reservation $r, int $seed): array
    {
        [$first, $last] = array_pad(explode(' ', $r->holder_name, 2), 2, 'García');
        $out = [];
        for ($i = 0; $i < max(1, $r->adults + $r->children); $i++) {
            $name = $i === 0 ? $first : self::FIRST[($seed + $i) % count(self::FIRST)];
            $foreign = self::NATIONALITY[$name] ?? null;
            $child = $i >= $r->adults;
            $num = 10000000 + (($seed + $i) * 7919) % 89999999;
            $out[] = [
                'first_name' => $name,
                'last_name' => $last,
                'second_last_name' => $foreign ? null : 'López',
                'document_type' => $child && ! $foreign ? 'DNI' : ($foreign ? 'PASAPORTE' : 'DNI'),
                'document_number' => $foreign ? $foreign.$num : $num.'TRWAGMYFPDXBNJZSQVHLCKE'[$num % 23],
                'document_support' => $foreign ? null : 'ABC'.substr((string) $num, 0, 6),
                'birth_date' => today()->subYears($child ? 8 + $i : 30 + ($seed + $i) % 35)->subDays($i * 41)->toDateString(),
                'document_issued_at' => today()->subYears(3)->toDateString(),
                'nationality' => $foreign ?? 'ES',
                'sex' => in_array($name, ['Marta', 'Lucía', 'Emma', 'Carmen', 'Sofía', 'Giulia', 'Laura'], true) ? 'M' : 'H',
                'address' => 'Calle Mayor '.(1 + $seed % 90),
                'postal_code' => '28013',
                'country' => $foreign ?? 'ES',
                'municipality_code' => $foreign ? null : '28079',
            ];
        }

        return $out;
    }

    /** Consumos en las estancias en curso: desayunos, parking, minibar. */
    private function charges(): void
    {
        $products = Product::active()->get()->groupBy('property_id');
        foreach (Reservation::where('status', Reservation::CHECKED_IN)->orderBy('id')->get() as $k => $r) {
            foreach (($products[$r->property_id] ?? collect())->whereIn('name', $k % 2 ? ['Minibar', 'Parking'] : ['Desayuno', 'Minibar']) as $p) {
                $this->folio->addProduct($r, $p, $p->name === 'Minibar' ? 2 : null, $this->owner?->id);
            }
        }
    }

    /** Facturas de las estancias terminadas (simplificadas y alguna completa) y una rectificativa. */
    private function invoices(): void
    {
        $done = Reservation::where('status', Reservation::CHECKED_OUT)->whereNull('group_id')->orderBy('departure')->get();
        $first = null;
        foreach ($done as $k => $r) {
            $company = $r->holder_name === 'Sofía Puig' || $k % 7 === 3;
            $customer = $company
                ? ['name' => 'Consultora Puig SL', 'tax_id' => 'B12345674', 'address' => 'Gran Via 1, Barcelona', 'country' => 'ES']
                : ['name' => $r->holder_name];
            $full = $company || (float) $r->total > 400; // completa (F1) a empresa o por importe; si no, simplificada
            if ($full && ! $company) {
                $customer += ['tax_id' => '12345678Z', 'address' => 'Calle Mayor 1, Madrid', 'country' => 'ES'];
            }
            try {
                // Emitida al salir, con su fecha (en orden: la cadena Verifactu va por fecha).
                $at = $r->departure->copy()->setTime(11, 0)->min(now());
                $invoice = $this->travel($at, fn () => $this->invoicing->issueForReservation($r, $full ? 'F1' : 'F2', $customer, $this->owner?->id));
                $first ??= $invoice;
            } catch (InvoicingError) {
                // Sin sociedad o sin nada que facturar: se sigue con la siguiente.
            }
        }
        if ($first) {
            $this->invoicing->rectify($first->refresh(), 'Se aplicó un descuento de fidelidad después de emitir la factura.', $this->owner?->id);
        }
    }

    /** Un grupo de cuatro habitaciones la semana que viene… y otro ya terminado y facturado. */
    private function group(): void
    {
        foreach (Property::orderBy('name')->get() as $k => $p) {
            $units = Unit::where('property_id', $p->id)->bookable()->with('unitType')->orderBy('sort')->get();
            if ($units->count() < 3) {
                continue;
            }
            $arrival = today()->addDays(26 + $k * 3)->toDateString();
            $departure = today()->addDays(28 + $k * 3)->toDateString();
            $group = $this->groups->create([
                'property_id' => $p->id, 'name' => $k ? 'Viaje de empresa Tecnalia' : 'Boda García-López',
                'arrival' => $arrival, 'departure' => $departure, 'contact_name' => $k ? 'Itziar Etxeberria' : 'Rocío García',
                'contact_email' => $k ? 'itziar@example.com' : 'rocio.garcia@example.com', 'contact_phone' => '+34 600 123 456',
                'notes' => $k ? 'Desayuno a las 7:30. Factura única a la empresa.' : 'Llegan después de la ceremonia, hacia las 21:00.',
                'override_restrictions' => true,
                'rooms' => $units->take(min(4, $units->count()))->values()->map(fn (Unit $u, int $i) => [
                    'unit_id' => $u->id, 'adults' => min(2, $u->unitType->capacity), 'guest_name' => self::FIRST[$i + 4].' '.($k ? 'Etxeberria' : 'García'),
                ])->all(),
            ]);
            $this->groups->pay($group, number_format((float) $group->reservations()->sum('total') / 2, 2, '.', ''), 'transfer');
        }
    }

    /** Fianza retenida en una estancia en curso y enlace de pago pendiente en una próxima. */
    private function cardPayments(): void
    {
        if ($r = Reservation::where('status', Reservation::CHECKED_IN)->where('channel', 'direct')->orderBy('id')->first()) {
            [$p] = $this->payments->createLink($r, '150.00', 'preauth', $this->owner?->id);
            $p->forceFill(['status' => 'authorized', 'description' => 'Fianza de la estancia', 'provider_ref' => 'pi_demo_'.Str::lower(Str::random(16)), 'paid_at' => now()->subHours(20)])->save();
        }
        if ($r = Reservation::where('status', Reservation::CONFIRMED)->where('channel', 'direct')->where('paid', 0)->where('arrival', '>', today()->addDays(2)->toDateString())->orderBy('arrival')->first()) {
            [$p] = $this->payments->createLink($r, number_format((float) $r->total * 0.3, 2, '.', ''), 'charge', $this->owner?->id);
            $p->forceFill(['description' => 'Señal del 30 % para confirmar la reserva'])->save();
        }
    }

    /** Turno de caja de ayer cerrado (con un pequeño descuadre) y el de hoy abierto. */
    private function cashShifts(): void
    {
        if (! $this->owner) {
            return;
        }
        foreach (Property::orderBy('name')->get() as $k => $p) {
            $this->travel(now()->subDay()->setTime(8, 0), function () use ($p) {
                $shift = $this->cash->open($p, $this->owner, '150.00');
                $this->cash->movement($shift, '-12.40', 'Compra de café y leche para los desayunos', $this->owner->id);
                $this->cash->movement($shift, '35.00', 'Venta de botella de vino en recepción', $this->owner->id);
                $expected = $this->cash->summary($shift)['expected_cash'] ?? '172.60';
                $this->travel(now()->setTime(22, 0), fn () => $this->cash->close($shift, number_format((float) $expected - 2.6, 2, '.', ''), null, null, 'Faltan 2,60 €: cambio mal dado en un cobro.', $this->owner));
            });
            if ($k === 0) {
                $shift = $this->cash->open($p, $this->owner, '150.00');
                $this->cash->movement($shift, '-8.00', 'Pilas para los mandos de la tele', $this->owner->id);
            }
        }
    }

    private function travel(Carbon $at, callable $fn): mixed
    {
        $real = now();
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
        try {
            return $fn();
        } finally {
            Carbon::setTestNow(app()->runningUnitTests() ? $real : null);
            CarbonImmutable::setTestNow(app()->runningUnitTests() ? $real : null);
        }
    }

    /** Parte de limpieza de hoy: salidas por limpiar, alguna por revisar, tareas y notas. */
    private function housekeepingReport(): void
    {
        $today = today()->toDateString();
        $leaving = Reservation::whereIn('status', [Reservation::CHECKED_IN, Reservation::CHECKED_OUT])->where('departure', $today)->pluck('unit_id');
        foreach (Unit::whereIn('id', $leaving)->get() as $u) {
            $this->housekeeping->set($u, 'dirty', $this->owner, 'checkout');
        }
        $staying = Reservation::where('status', Reservation::CHECKED_IN)->where('departure', '>', $today)->with('unit')->orderBy('id')->get();
        foreach ($staying->take(2) as $r) {
            $this->housekeeping->set($r->unit, 'inspect', $this->owner, 'manual');
        }
        foreach ($staying->take(4) as $k => $r) {
            HousekeepingTask::create(['property_id' => $r->property_id, 'unit_id' => $r->unit_id, 'date' => $today, 'task' => ['towels', 'sheets', 'amenities', 'towels'][$k], 'user_name' => 'Limpieza']);
        }
        foreach (Unit::whereIn('id', $leaving)->orderBy('sort')->take(2)->get() as $k => $u) {
            HousekeepingNote::create(['property_id' => $u->property_id, 'unit_id' => $u->id, 'date' => $today, 'planned_time' => $k ? '12:30' : '11:00',
                'note' => $k ? 'Revisar la cisterna: el huésped dijo que gotea.' : 'Llegada a las 14:00: prioridad.', 'user_name' => 'Recepción']);
        }
    }

    /** Encuestas contestadas de las estancias terminadas (alguna baja, con comentario). */
    private function surveysAnswered(): void
    {
        $comments = [
            'Todo perfecto, volveremos seguro. El desayuno, de diez.',
            'Muy limpio y tranquilo. La cama algo dura.',
            null,
            'El agua caliente tardaba mucho y nadie respondió al teléfono por la noche.',
            'Personal muy amable. Gracias por la botella de bienvenida.',
        ];
        foreach (Reservation::where('status', Reservation::CHECKED_OUT)->orderBy('departure')->get() as $k => $r) {
            if ($k % 3 === 2) {
                continue; // no todos contestan
            }
            $this->surveys->issueLink($r);
            $survey = Survey::where('reservation_id', $r->id)->first();
            $low = $k % 5 === 3;
            $scores = $this->surveys->questions($r->property_id, true)->mapWithKeys(fn ($q, $i) => [$q->id => $low ? 2 + ($i % 2) : 4 + (($k + $i) % 2)])->all();
            $this->travel($r->departure->copy()->setTime(19, 0), fn () => $this->surveys->answer($survey, $scores, $comments[$k % count($comments)]));
        }
    }

    /** Registro de emails enviados a los huéspedes (confirmación, recordatorio y reseña). */
    private function emailLog(): void
    {
        foreach (Reservation::whereNotNull('holder_email')->where('status', '!=', Reservation::PENDING)->orderBy('arrival')->get() as $k => $r) {
            $log = fn (string $kind, string $subject, $at, string $status = 'sent') => GuestEmailLog::create([
                'reservation_id' => $r->id, 'kind' => $kind, 'to' => $r->holder_email, 'subject' => $subject, 'status' => $status,
                'error' => $status === 'failed' ? 'Buzón lleno (552 Mailbox full).' : null, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $log('confirmation', "Reserva confirmada · {$r->code}", $r->created_at);
            if ($r->arrival->lte(today()->addDays(2))) {
                $log('reminder', 'Te esperamos pronto', $r->arrival->copy()->subDays(2)->setTime(10, 5), $k % 17 === 5 ? 'failed' : 'sent');
            }
            if ($r->status === Reservation::CHECKED_OUT) {
                $log('review', '¿Qué tal tu estancia?', $r->departure->copy()->setTime(18, 0));
            }
        }
    }

    /** Configuración que falta para enseñar: tasa turística e INE en los dos alojamientos. */
    private function settings(): void
    {
        foreach (Property::all() as $p) {
            $p->forceFill(array_filter([
                'tourist_tax' => $p->tourist_tax ? null : ['enabled' => true, 'region' => 'cataluna', 'rate' => '1.00', 'max_nights' => 7, 'exempt_under' => 17, 'long_from' => null, 'long_percent' => 0, 'low_months' => [], 'low_percent' => 0, 'concept' => 'Impuesto sobre las estancias en establecimientos turísticos'],
                'ine_survey' => $p->ine_survey ? null : ['type' => 'Casa rural', 'category' => 'Otras', 'registry' => 'CR-BU-00456', 'postal_code' => $p->postal_code ?: '09003', 'municipality' => $p->city ?: 'Burgos', 'phone' => '947 000 000', 'url' => null, 'beds' => null, 'staff_unpaid' => null, 'staff_fixed' => '3', 'staff_temporary' => '1'],
            ], fn ($v) => $v !== null))->save();
        }
    }

    /**
     * Fotos de ejemplo (dibujadas con GD: cielo, pared, cama y ventana) en las
     * unidades que no tienen ninguna, y en los productos destacados.
     */
    private function photos(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            return;
        }
        $palette = [[214, 196, 170], [190, 205, 214], [210, 190, 200], [200, 214, 190], [225, 210, 180]];
        foreach (Unit::with('photos')->orderBy('property_id')->orderBy('sort')->get() as $k => $u) {
            if ($u->photos->isNotEmpty()) {
                continue;
            }
            $files = [];
            foreach ([0, 1] as $v) {
                $files[] = $this->drawRoom($palette[($k + $v) % count($palette)], $v, "{$u->name}-{$v}");
            }
            $this->photos->add($u, $files);
        }
        $icons = ['Botella de cava' => [120, 160, 90], 'Cuna' => [200, 170, 140], 'Mascota' => [170, 140, 110], 'Desayuno' => [230, 180, 90], 'Parking' => [120, 130, 150]];
        foreach (Product::where('upsell', true)->whereNull('image')->get() as $p) {
            $file = $this->drawRoom($icons[$p->name] ?? [180, 180, 180], 2, 'producto');
            $encoded = $this->photos->encode($file, Product::IMAGE_SIZE);
            $name = 'product-'.Str::lower(Str::random(12)).'.webp';
            $p->forceFill(['image' => $name])->save();
            app(TenantStorage::class)->put($p->imagePath(), $encoded['bytes']);
        }
    }

    /** @param  array{0: int, 1: int, 2: int}  $wall */
    private function drawRoom(array $wall, int $variant, string $name): UploadedFile
    {
        $w = 1200;
        $h = 800;
        $im = imagecreatetruecolor($w, $h);
        $c = fn (int $r, int $g, int $b) => imagecolorallocate($im, max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
        // Pared con degradado y suelo de madera.
        for ($y = 0; $y < $h * 0.68; $y++) {
            $t = $y / ($h * 0.68);
            imageline($im, 0, $y, $w, $y, $c((int) ($wall[0] + 25 * $t), (int) ($wall[1] + 20 * $t), (int) ($wall[2] + 15 * $t)));
        }
        imagefilledrectangle($im, 0, (int) ($h * 0.68), $w, $h, $c(150, 110, 75));
        for ($x = 0; $x < $w; $x += 90) {
            imageline($im, $x, (int) ($h * 0.68), $x - 60, $h, $c(130, 92, 60));
        }
        if ($variant === 2) {
            // Producto: un bodegón sencillo sobre la mesa.
            imagefilledrectangle($im, 300, 480, 900, 520, $c(110, 80, 55));
            imagefilledellipse($im, 600, 380, 260, 200, $c($wall[0] - 60, $wall[1] - 60, $wall[2] - 60));
            imagefilledellipse($im, 600, 330, 120, 90, $c(250, 245, 235));
        } else {
            // Ventana con cielo.
            $wx = $variant ? 760 : 140;
            imagefilledrectangle($im, $wx, 110, $wx + 300, 400, $c(250, 250, 245));
            for ($y = 125; $y < 385; $y++) {
                imageline($im, $wx + 15, $y, $wx + 285, $y, $c(150 + (int) (($y - 125) / 3), 195, 235));
            }
            imageline($im, $wx + 150, 125, $wx + 150, 385, $c(250, 250, 245));
            imagefilledellipse($im, $wx + 220, 190, 70, 70, $c(255, 236, 160));
            // Cama con cabecero, edredón y almohadas.
            $bx = $variant ? 160 : 520;
            imagefilledrectangle($im, $bx, 300, $bx + 520, 470, $c($wall[0] - 80, $wall[1] - 80, $wall[2] - 80));
            imagefilledrectangle($im, $bx - 20, 450, $bx + 540, 640, $c(245, 243, 238));
            imagefilledrectangle($im, $bx - 20, 520, $bx + 540, 640, $c($wall[0] - 30, $wall[1] - 50, $wall[2] - 20));
            imagefilledellipse($im, $bx + 130, 450, 200, 70, $c(255, 255, 252));
            imagefilledellipse($im, $bx + 390, 450, 200, 70, $c(255, 255, 252));
            // Mesilla y lámpara.
            $nx = $variant ? $bx + 580 : $bx - 140;
            imagefilledrectangle($im, $nx, 500, $nx + 100, 620, $c(120, 85, 55));
            imagefilledpolygon($im, [$nx + 20, 420, $nx + 80, 420, $nx + 95, 470, $nx + 5, 470], $c(250, 230, 190));
            imageline($im, $nx + 50, 470, $nx + 50, 500, $c(60, 60, 60));
        }
        $path = tempnam(sys_get_temp_dir(), 'demo').'.jpg';
        imagejpeg($im, $path, 85);
        imagedestroy($im);

        return new UploadedFile($path, Str::slug($name).'.jpg', 'image/jpeg', null, true);
    }
}
