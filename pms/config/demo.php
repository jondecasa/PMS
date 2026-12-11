<?php

/*
 * Cuentas de demostración que se pueden regenerar con las fechas de hoy
 * (botón en la interfaz y comando demo:reset). Regenerar BORRA reservas,
 * huéspedes, cargos, cobros y facturas de la cuenta: nunca debe estar
 * activo para cuentas reales. Por defecto solo en local.
 */
return [
    'enabled' => (bool) env('DEMO_RESET', env('APP_ENV') === 'local'),
    'tenants' => array_values(array_filter(array_map('trim', explode(',', (string) env('DEMO_TENANTS', 'olivar,hotel,hostal-mar'))))),
    // Botones de Configuración → Demo: cada uno abre (y regenera) su espacio demo.
    'spaces' => ['apartments' => env('DEMO_APARTMENTS', 'olivar'), 'hotel' => env('DEMO_HOTEL', 'hotel')],
];
