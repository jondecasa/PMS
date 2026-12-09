<?php

namespace App\Modules\Activity;

use App\Models\User;
use App\Modules\Activity\Models\ActivityLog;
use App\Modules\Cash\Models\CashShift;
use App\Modules\Customers\Models\Customer;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\Unit;
use App\Modules\Reservations\Models\Charge;
use App\Modules\Reservations\Models\Payment;
use App\Modules\Reservations\Models\Reservation;
use App\Tenancy\Encryption\TenantEncrypted;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Registro de actividad: quién hizo qué y cuándo.
 *
 * - Accesos: entradas, intentos fallidos, salidas, doble factor y contraseña.
 * - Cambios en reservas, cobros, cargos, facturas, caja, clientes, unidades,
 *   alojamientos, sociedades y equipo, con el valor de antes y el de después
 *   (los datos cifrados y las contraseñas solo constan como cambiados).
 *
 * Solo lo que hace una persona (peticiones web y API): las tareas programadas,
 * la sincronización de canales en segundo plano y los datos demo no se apuntan.
 */
class Activity
{
    /** Para desactivarlo en procesos masivos (reinicio de la demo). */
    public static bool $enabled = true;

    /** Modelo => [tipo, campos que cuentan (null: todos), campo con su nombre]. */
    public const MODELS = [
        Reservation::class => ['reservation', ['status', 'arrival', 'departure', 'unit_id', 'adults', 'children', 'total', 'holder_name', 'holder_email', 'holder_phone', 'channel', 'notes', 'customer_id', 'group_id'], 'code'],
        Payment::class => ['payment', ['amount', 'method', 'note'], null],
        Charge::class => ['charge', ['concept', 'quantity', 'unit_price', 'amount', 'voided_at', 'void_reason'], 'concept'],
        Invoice::class => ['invoice', ['status', 'voided_at', 'void_reason', 'customer_name', 'customer_tax_id'], 'number'],
        CashShift::class => ['cash_shift', ['opening_float', 'closed_at', 'counted_cash', 'difference'], null],
        Customer::class => ['customer', ['name', 'email', 'phone', 'vip', 'blocked', 'blocked_reason'], 'name'],
        Unit::class => ['unit', ['name', 'unit_type_id', 'base_rate', 'maintenance', 'maintenance_reason'], 'name'],
        Property::class => ['property', null, 'name'],
        LegalEntity::class => ['legal_entity', null, 'name'],
        User::class => ['user', ['name', 'email', 'role', 'all_properties', 'password', 'two_factor_required', 'locale'], 'name'],
    ];

    /** Nunca cuentan como cambio. */
    private const IGNORED = ['id', 'tenant_id', 'created_at', 'updated_at', 'remember_token', 'auto_inspect_last_run', 'booking_slug'];

    /** Se apunta que cambiaron, pero no el valor. */
    private const SECRET = '/password|secret|token|recovery|certificate|wrapped_key/';

    /** Ejecuta sin apuntar nada (procesos masivos como el reinicio de la demo). */
    public static function muted(callable $fn): mixed
    {
        $prev = self::$enabled;
        self::$enabled = false;
        try {
            return $fn();
        } finally {
            self::$enabled = $prev;
        }
    }

    public static function register(): void
    {
        foreach (array_keys(self::MODELS) as $class) {
            $class::created(fn (Model $m) => app(self::class)->model('created', $m));
            $class::updated(fn (Model $m) => app(self::class)->model('updated', $m));
            $class::deleted(fn (Model $m) => app(self::class)->model('deleted', $m));
        }
    }

    /** Evento de acceso o de seguridad (auth.login, auth.two_factor_enabled…). */
    public function auth(string $event, ?User $user, array $context = [], ?User $subject = null): void
    {
        $this->write([
            'event' => 'auth.'.$event,
            'user_id' => $user?->id, 'user_name' => $user?->name,
            'subject_type' => $subject ? 'user' : null, 'subject_id' => $subject ? (string) $subject->id : null,
            'subject_label' => $subject?->name,
            'context' => $context ?: null,
        ]);
    }

    public function model(string $action, Model $m): void
    {
        if (! $this->active()) {
            return;
        }
        [$type, $fields, $labelField] = self::MODELS[$m::class];

        $changes = null;
        if ($action === 'updated') {
            $changes = [];
            foreach (array_keys($m->getChanges()) as $field) {
                if (in_array($field, self::IGNORED, true) || ($fields !== null && ! in_array($field, $fields, true))) {
                    continue;
                }
                $changes[$field] = [$this->value($m, $field, $m->getRawOriginal($field)), $this->value($m, $field, $m->getAttributes()[$field] ?? null)];
            }
            if ($changes === []) {
                return; // nada que interese (p. ej. solo el estado de limpieza)
            }
        }

        $this->write([
            'event' => "{$type}.{$action}",
            'subject_type' => $type,
            'subject_id' => (string) $m->getKey(),
            'subject_label' => $this->label($m, $labelField),
            'property_id' => $m->getAttribute('property_id') ?: ($m instanceof Property ? $m->id : null),
            'changes' => $changes,
            'context' => $action === 'created' ? $this->summary($m, $type) : null,
        ]);
    }

    private function active(): bool
    {
        return self::$enabled && app(TenantContext::class)->check()
            && (! app()->runningInConsole() || app()->runningUnitTests());
    }

    private function write(array $row): void
    {
        if (! $this->active()) {
            return;
        }
        $request = request();
        $user = auth()->user();
        ActivityLog::create([
            'user_id' => $user?->id, 'user_name' => $user?->name,
            ...array_filter($row, fn ($v) => $v !== null),
            'ip' => $request?->ip(),
            'user_agent' => mb_substr((string) $request?->userAgent(), 0, 255) ?: null,
            'created_at' => now(),
        ]);
    }

    private function value(Model $m, string $field, mixed $raw): mixed
    {
        $cast = $m->getCasts()[$field] ?? null;
        if ($raw === null) {
            return null;
        }
        if (preg_match(self::SECRET, $field) || $cast === TenantEncrypted::class || $cast === 'encrypted') {
            return '***';
        }
        if (in_array($cast, ['array', 'json', 'object', 'collection'], true) || is_array($raw)) {
            return '…';
        }
        if (in_array($cast, ['boolean', 'bool'], true)) {
            return (bool) $raw;
        }
        if (is_string($raw) && preg_match('/^(\d{4}-\d{2}-\d{2}) 00:00:00$/', $raw, $d)) {
            return $d[1];
        }

        return is_string($raw) ? mb_substr($raw, 0, 200) : $raw;
    }

    private function label(Model $m, ?string $field): ?string
    {
        if ($field) {
            return mb_substr((string) $m->getAttribute($field), 0, 160) ?: null;
        }
        $reservation = $m->getAttribute('reservation_id');

        return $reservation ? DB::table('reservations')->where('id', $reservation)->value('code') : null;
    }

    /** Lo esencial de un alta, para leer el registro sin abrir la ficha. */
    private function summary(Model $m, string $type): ?array
    {
        $keys = match ($type) {
            'reservation' => ['arrival', 'departure', 'holder_name', 'channel', 'total'],
            'payment' => ['amount', 'method'],
            'charge' => ['quantity', 'amount'],
            'invoice' => ['type', 'total', 'customer_name'],
            'cash_shift' => ['opening_float'],
            'user' => ['email', 'role'],
            default => [],
        };
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->value($m, $k, $m->getAttributes()[$k] ?? null);
        }

        return array_filter($out, fn ($v) => $v !== null) ?: null;
    }
}
