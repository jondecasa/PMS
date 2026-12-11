<?php

namespace App\Http;

/**
 * Las rutas antiguas en español y su equivalente en inglés, segmento a segmento.
 * Sirve para redirigir los enlaces viejos (emails ya enviados, marcadores) a la
 * ruta nueva: ver App\Http\Middleware\RedirectLegacyPaths.
 */
final class RouteNames
{
    /** Segmento en español => segmento en inglés. */
    public const SEGMENTS = [
        'abrir' => 'open', 'activa' => 'active', 'actividad' => 'activity', 'actualizar' => 'update',
        'ajustes' => 'settings', 'alertas' => 'alerts', 'alojamiento' => 'property', 'alojamientos' => 'properties',
        'anular' => 'void', 'aviso-legal' => 'legal-notice', 'buscar' => 'search', 'caja' => 'cash',
        'calendario' => 'calendar', 'canales' => 'channels', 'cancelar' => 'cancel', 'capturar' => 'capture',
        'cargos' => 'charges', 'cerrar' => 'close', 'certificado' => 'certificate', 'certificado-pruebas' => 'test-certificate',
        'clientes' => 'customers', 'cobro' => 'payment', 'cobros' => 'payments', 'cobros-tarjeta' => 'card-payments',
        'codigo' => 'code', 'codigos' => 'codes', 'comparador' => 'compare', 'configuracion' => 'settings',
        'confirmar' => 'confirm', 'contrasena' => 'password', 'correo' => 'mail', 'correspondencias' => 'mappings',
        'costes' => 'costs', 'datos' => 'details', 'devolver' => 'refund', 'diseno' => 'design', 'disponibles' => 'available',
        'doble-factor' => 'two-factor', 'encuesta' => 'survey', 'encuestas' => 'surveys', 'enlace' => 'link',
        'enlace-checkin' => 'checkin-link', 'entrar' => 'sign-in', 'enviar' => 'send', 'equipo' => 'team',
        'estado' => 'status', 'estructura' => 'structure', 'facturar' => 'invoice', 'facturas' => 'invoices',
        'fiscal' => 'tax', 'foto' => 'photo', 'fotos' => 'photos', 'fusionar' => 'merge', 'grupos' => 'groups',
        'habitaciones' => 'rooms', 'hoy' => 'today', 'huespedes' => 'guests', 'idioma' => 'language',
        'imagen' => 'image', 'iniciar' => 'start', 'informes' => 'reports', 'leido' => 'read', 'liberar' => 'release',
        'limpieza' => 'housekeeping', 'mantenimiento' => 'maintenance', 'mensajes' => 'messages',
        'metodo-pago' => 'payment-method', 'motor-reservas' => 'booking-engine', 'mover' => 'move',
        'movimientos' => 'movements', 'niveles' => 'levels', 'no-leido' => 'unread', 'nota' => 'note',
        'notificacion' => 'notification', 'orden' => 'order', 'pagar' => 'pay', 'pago' => 'pay', 'parte' => 'report',
        'parte-ses' => 'ses-report', 'perfil' => 'profile', 'permitido' => 'allowed', 'pintar' => 'paint',
        'planes' => 'plans', 'plataforma' => 'platform', 'precios' => 'prices', 'preguntas' => 'questions',
        'presupuesto' => 'quote', 'privacidad' => 'privacy', 'probar-buzon' => 'test-inbox', 'probar-envio' => 'test-send',
        'producto-foto' => 'product-photo', 'productos' => 'products', 'promociones' => 'promotions',
        'quitar' => 'clear', 'recalcular' => 'recalculate', 'recibir' => 'receive', 'rectificar' => 'rectify',
        'regenerar' => 'regenerate', 'reintentar' => 'retry', 'reservas' => 'reservations', 'respuesta' => 'reply',
        'restricciones' => 'restrictions', 'resultados' => 'results', 'ses-reserva' => 'ses-booking',
        'simulado' => 'simulated', 'simular' => 'simulate', 'sin-acceso' => 'no-access', 'sociedades' => 'companies',
        'suscripcion' => 'subscription', 'tarea' => 'task', 'tarifa' => 'rate', 'tarifas' => 'rates',
        'tasa-turistica' => 'tourist-tax', 'temporadas' => 'seasons', 'tipologias' => 'room-types',
        'unidades' => 'units', 'unidades-libres' => 'free-units', 'usuario' => 'user', 'ventas' => 'sales',
        'vigente' => 'current', 'vista-previa' => 'preview', 'vuelta' => 'return',
    ];

    /** En la plataforma, las «tarifas» son las listas de precios de Kaku. */
    private const PLATFORM = ['tarifa' => 'price-list', 'tarifas' => 'price-lists'];

    /** La ruta en inglés de una ruta antigua, o null si no tiene nada en español. */
    public static function translate(string $path): ?string
    {
        $parts = explode('/', trim($path, '/'));
        if ($parts === [''] || ! isset(self::SEGMENTS[$parts[0]])) {
            return null;
        }
        // En la web comercial, /precios es la página de precios de Kaku.
        if ($parts === ['precios']) {
            return '/pricing';
        }
        $platform = $parts[0] === 'plataforma';
        $out = array_map(fn (string $p) => ($platform ? (self::PLATFORM[$p] ?? null) : null) ?? self::SEGMENTS[$p] ?? $p, $parts);

        return '/'.implode('/', $out);
    }
}
