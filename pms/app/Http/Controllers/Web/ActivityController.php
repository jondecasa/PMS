<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Roles;
use App\Modules\Activity\Models\ActivityLog;
use App\Modules\Properties\Models\Unit;
use App\Modules\Properties\Models\UnitType;
use App\Modules\Reservations\Models\Payment;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Registro de actividad de la cuenta: quién hizo qué y cuándo, con filtros. Solo administradores. */
class ActivityController extends Controller
{
    public const PER_PAGE = 50;

    /** Grupos del filtro → tipos de evento que incluyen. */
    public const CATEGORIES = [
        'auth' => ['Accesos y seguridad', ['auth']],
        'reservation' => ['Reservas', ['reservation']],
        'money' => ['Cobros, cargos y caja', ['payment', 'charge', 'cash_shift']],
        'invoice' => ['Facturas', ['invoice']],
        'customer' => ['Clientes', ['customer']],
        'team' => ['Equipo', ['user']],
        'settings' => ['Configuración', ['property', 'legal_entity', 'unit']],
    ];

    public const TYPES = [
        'reservation' => 'Reserva', 'payment' => 'Cobro', 'charge' => 'Cargo', 'invoice' => 'Factura',
        'cash_shift' => 'Turno de caja', 'customer' => 'Cliente', 'unit' => 'Unidad', 'property' => 'Alojamiento',
        'legal_entity' => 'Sociedad', 'user' => 'Usuario',
    ];

    public const ACTIONS = ['created' => 'alta', 'updated' => 'cambio', 'deleted' => 'borrado'];

    public const AUTH = [
        'login' => 'Entró',
        'login_failed' => 'Intento de entrada fallido',
        'invitation_accepted' => 'Aceptó la invitación y eligió su contraseña',
        'logout' => 'Salió',
        'demo_switch' => 'Cambió de usuario en la demo',
        'two_factor_failed' => 'Código de doble factor incorrecto',
        'two_factor_enabled' => 'Activó el doble factor',
        'two_factor_disabled' => 'Desactivó el doble factor',
        'two_factor_reset' => 'Quitó el doble factor a un usuario',
        'recovery_code_used' => 'Entró con un código de recuperación',
        'recovery_codes_regenerated' => 'Generó códigos de recuperación nuevos',
        'api_token' => 'Creó un acceso a la API',
    ];

    public const METHODS = [
        'password' => 'con contraseña', 'two_factor' => 'con doble factor',
        'recovery_code' => 'con código de recuperación', 'trusted_device' => 'en un equipo de confianza',
    ];

    public const FIELDS = [
        'status' => 'Estado', 'arrival' => 'Llegada', 'departure' => 'Salida', 'unit_id' => 'Unidad', 'adults' => 'Adultos',
        'children' => 'Niños', 'total' => 'Total', 'holder_name' => 'Titular', 'holder_email' => 'Email del titular',
        'holder_phone' => 'Teléfono del titular', 'channel' => 'Canal', 'notes' => 'Notas', 'customer_id' => 'Ficha de cliente',
        'group_id' => 'Grupo', 'amount' => 'Importe', 'method' => 'Forma de pago', 'note' => 'Nota', 'concept' => 'Concepto',
        'quantity' => 'Cantidad', 'unit_price' => 'Precio', 'voided_at' => 'Anulado', 'void_reason' => 'Motivo de anulación',
        'customer_name' => 'Cliente', 'customer_tax_id' => 'NIF del cliente', 'opening_float' => 'Fondo inicial',
        'closed_at' => 'Cierre', 'counted_cash' => 'Efectivo contado', 'difference' => 'Descuadre', 'name' => 'Nombre',
        'email' => 'Email', 'phone' => 'Teléfono', 'vip' => 'VIP', 'blocked' => 'Lista negra', 'blocked_reason' => 'Motivo',
        'unit_type_id' => 'Tipología', 'base_rate' => 'Precio base', 'maintenance' => 'Mantenimiento',
        'maintenance_reason' => 'Motivo del mantenimiento', 'role' => 'Rol', 'all_properties' => 'Todos los alojamientos',
        'password' => 'Contraseña', 'two_factor_required' => 'Doble factor obligatorio', 'locale' => 'Idioma', 'type' => 'Tipo',
    ];

    public function index(Request $request): Response
    {
        $f = $request->validate([
            'user' => ['nullable', 'integer'],
            'category' => ['nullable', 'in:'.implode(',', array_keys(self::CATEGORIES))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $q = ActivityLog::query()->orderByDesc('id');
        if ($f['user'] ?? null) {
            $q->where('user_id', $f['user']);
        }
        if ($f['category'] ?? null) {
            $prefixes = self::CATEGORIES[$f['category']][1];
            $q->where(fn ($w) => collect($prefixes)->each(fn ($p) => $w->orWhere('event', 'like', $p.'.%')));
        }
        if ($f['from'] ?? null) {
            $q->where('created_at', '>=', $f['from'].' 00:00:00');
        }
        if ($f['to'] ?? null) {
            $q->where('created_at', '<=', $f['to'].' 23:59:59');
        }
        if ($f['q'] ?? null) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($f['q'])).'%';
            $q->where(fn ($w) => $w->whereRaw('lower(subject_label) like ?', [$like])->orWhereRaw('lower(user_name) like ?', [$like]));
        }

        $page = $q->simplePaginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('Activity', [
            'filters' => array_filter($f, fn ($v) => $v !== null),
            'rows' => collect($page->items())->map(fn (ActivityLog $a) => $this->row($a)),
            'next' => $page->nextPageUrl(),
            'prev' => $page->previousPageUrl(),
            'users' => User::orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name]),
            'categories' => array_map(fn ($c) => __($c[0]), self::CATEGORIES),
            'fields' => array_map(fn ($l) => __($l), self::FIELDS),
            'names' => [
                'unit_id' => Unit::pluck('name', 'id'),
                'unit_type_id' => UnitType::pluck('name', 'id'),
                'method' => array_map(fn ($l) => __($l), Payment::METHODS),
                'role' => array_map(fn ($r) => __($r['label']), Roles::ROLES),
            ],
        ]);
    }

    private function row(ActivityLog $a): array
    {
        [$type, $action] = explode('.', $a->event, 2) + [1 => ''];
        $what = $type === 'auth'
            ? __(self::AUTH[$action] ?? $action)
            : __(self::TYPES[$type] ?? $type).' · '.__(self::ACTIONS[$action] ?? $action);
        if ($type === 'auth' && isset($a->context['method'])) {
            $what .= ' '.__(self::METHODS[$a->context['method']] ?? $a->context['method']);
        }

        return [
            'id' => $a->id,
            'at' => $a->created_at->toIso8601String(),
            'user' => $a->user_name,
            'event' => $a->event,
            'type' => $type,
            'what' => $what,
            'subject' => $a->subject_label,
            'subject_type' => $a->subject_type,
            'subject_id' => $a->subject_id,
            'changes' => $a->changes,
            'context' => collect($a->context ?? [])->except('method')->all() ?: null,
            'ip' => $a->ip,
            'device' => $this->device($a->user_agent),
        ];
    }

    /** «Chrome · Windows», sin el user agent entero. */
    private function device(?string $ua): ?string
    {
        if (! $ua) {
            return null;
        }
        $browser = collect(['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'])
            ->first(fn ($name, $needle) => str_contains($ua, $needle));
        $os = collect(['Windows' => 'Windows', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Mac OS' => 'macOS', 'Linux' => 'Linux'])
            ->first(fn ($name, $needle) => str_contains($ua, $needle));

        return implode(' · ', array_filter([$browser, $os])) ?: mb_substr($ua, 0, 40);
    }
}
