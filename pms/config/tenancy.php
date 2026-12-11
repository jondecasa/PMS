<?php

return [

    /*
    | Clave maestra que envuelve (cifra) la clave de datos de cada cliente.
    | En local es la clave de la aplicación (APP_KEY); en producción se sustituye por un
    | servicio de gestión de claves (KMS) con el driver 'kms'.
    */
    'key_wrapper' => env('TENANT_KEY_WRAPPER', 'local'),
    'master_key' => env('TENANT_MASTER_KEY'),

    // Cifrado de los datos sensibles de cada cliente (documentos de identidad).
    'cipher' => 'aes-256-gcm',

    // Nombre de la variable de sesión de PostgreSQL que leen las políticas RLS.
    'pg_setting' => 'app.tenant_id',
];
