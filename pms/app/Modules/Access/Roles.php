<?php

namespace App\Modules\Access;

/**
 * Roles del equipo de un cliente y lo que puede hacer cada uno.
 *
 * Dos ejes independientes:
 *  - QUÉ alojamientos ve un usuario: todos o los asignados (PropertyAccess).
 *  - QUÉ puede hacer en ellos: su rol (este mapa).
 *
 * Cada permiso es un Gate del framework ("can:reservations.manage"), así que se
 * aplica igual en rutas web, API y en la interfaz.
 */
class Roles
{
    public const PERMISSIONS = [
        'frontdesk.view' => 'Ver Hoy, planning y fichas de reserva',
        'reservations.manage' => 'Crear, mover y cancelar reservas; check-in y check-out',
        'folio.manage' => 'Cargos extra y cobros',
        'invoices.view' => 'Ver facturas',
        'invoices.issue' => 'Emitir facturas',
        'invoices.correct' => 'Rectificar y anular facturas',
        'housekeeping' => 'Estado de limpieza de las unidades',
        'payments.refund' => 'Devolver cobros con tarjeta',
        'rates.manage' => 'Tarifas: precio por noche en el calendario',
        'reports.view' => 'Ver informes: ocupación, ingresos, caja y facturación',
        'settings' => 'Configuración: sociedades, alojamientos y equipo',
    ];

    public const ROLES = [
        'propietario' => [
            'label' => 'Propietario',
            'description' => 'Todo, incluida la configuración. Ve siempre todos los alojamientos.',
            'permissions' => '*',
        ],
        'gerente' => [
            'label' => 'Gerente',
            'description' => 'Toda la recepción, las tarifas y la facturación, también rectificar y anular, e informes. Sin configuración.',
            'permissions' => ['frontdesk.view', 'reservations.manage', 'folio.manage', 'rates.manage', 'invoices.view', 'invoices.issue', 'invoices.correct', 'housekeeping', 'payments.refund', 'reports.view'],
        ],
        'recepcion' => [
            'label' => 'Recepción',
            'description' => 'Reservas, check-in y check-out, cargos, cobros y emitir facturas. No rectifica ni anula facturas.',
            'permissions' => ['frontdesk.view', 'reservations.manage', 'folio.manage', 'invoices.view', 'invoices.issue', 'housekeeping'],
        ],
        'limpieza' => [
            'label' => 'Limpieza',
            'description' => 'Solo el tablero de limpieza. No ve nombres ni datos de huéspedes.',
            'permissions' => ['housekeeping'],
        ],
        'contabilidad' => [
            'label' => 'Contabilidad',
            'description' => 'Solo facturas: consultar, rectificar y anular. No toca reservas.',
            'permissions' => ['invoices.view', 'invoices.correct'],
        ],
    ];

    public static function allows(?string $role, string $permission): bool
    {
        $perms = self::ROLES[$role]['permissions'] ?? [];

        return $perms === '*' || in_array($permission, $perms, true);
    }

    /** @return array<int, string> */
    public static function permissionsOf(?string $role): array
    {
        $perms = self::ROLES[$role]['permissions'] ?? [];

        return $perms === '*' ? array_keys(self::PERMISSIONS) : $perms;
    }

    /** Página de inicio según lo que puede hacer el rol. */
    public static function home(?string $role): string
    {
        return match (true) {
            self::allows($role, 'frontdesk.view') => '/today',
            self::allows($role, 'housekeeping') => '/housekeeping',
            self::allows($role, 'invoices.view') => '/invoices',
            default => '/no-access',
        };
    }
}
