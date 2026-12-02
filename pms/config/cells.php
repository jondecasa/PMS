<?php

/*
|--------------------------------------------------------------------------
| Arquitectura por celdas
|--------------------------------------------------------------------------
|
| Una celda es una instalación completa del PMS (app, colas, Redis y base de
| datos) que da servicio a un grupo de clientes. Todas las celdas ejecutan el
| mismo código; solo cambia esta configuración.
|
| El directorio es el plano de control global: guarda qué celda aloja a cada
| cliente y decide dónde se crea un cliente nuevo.
|
*/

return [

    // Identificador de ESTA celda. Cada despliegue tiene el suyo.
    'id' => env('CELL_ID', 'cell-local-1'),

    // Esta instalación también expone el directorio (true en local y en el
    // servicio de directorio; false en las celdas de producción).
    'serves_directory' => env('CELL_SERVES_DIRECTORY', true),

    // Conexión de base de datos del directorio.
    'directory_connection' => 'directory',

    // Clientes por celda antes de dejar de colocar clientes nuevos en ella.
    'default_capacity' => (int) env('CELL_DEFAULT_CAPACITY', 200),

    // Cómo se identifica al cliente en cada petición:
    //  - subdominio: {slug}.{central_domain}
    //  - cabecera X-Tenant (API, integraciones, desarrollo)
    'central_domain' => env('CENTRAL_DOMAIN', 'pms.test'),
    'tenant_header' => 'X-Tenant',
    'allow_header_resolution' => env('TENANT_ALLOW_HEADER', true),

    // Segundos que se cachea la resolución cliente -> celda en el directorio.
    'route_cache_ttl' => 300,
];
