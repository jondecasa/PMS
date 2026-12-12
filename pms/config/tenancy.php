<?php

return [

    /*
    | Quién envuelve (cifra) la clave de datos de cada cliente:
    | - local: una clave maestra en el entorno (TENANT_MASTER_KEY; en desarrollo, APP_KEY).
    | - aws: AWS KMS. La clave maestra no sale de AWS y cada uso queda en CloudTrail.
    | - vault: HashiCorp Vault / OpenBao (motor Transit), en cualquier nube o en servidores propios.
    | Para pasar de una a otra, o rotar la clave maestra: php artisan tenancy:rewrap-keys
    */
    'key_wrapper' => env('TENANT_KEY_WRAPPER', 'local'),
    'master_key' => env('TENANT_MASTER_KEY'),
    // Claves maestras anteriores (separadas por comas): solo para abrir lo envuelto antes de una rotación.
    'previous_master_keys' => array_filter(explode(',', (string) env('TENANT_MASTER_KEY_PREVIOUS', ''))),

    'kms' => [
        'aws' => [
            'region' => env('TENANT_KMS_AWS_REGION', env('AWS_DEFAULT_REGION', '')),
            'key_id' => env('TENANT_KMS_AWS_KEY_ID', ''),      // ARN o alias de la clave simétrica
            'access_key' => env('AWS_ACCESS_KEY_ID', ''),
            'secret_key' => env('AWS_SECRET_ACCESS_KEY', ''),
            'session_token' => env('AWS_SESSION_TOKEN'),
            'endpoint' => env('TENANT_KMS_AWS_ENDPOINT'),     // opcional: FIPS, VPC endpoint o LocalStack
        ],
        'vault' => [
            'address' => env('TENANT_KMS_VAULT_ADDR', ''),
            'token' => env('TENANT_KMS_VAULT_TOKEN', ''),
            'key' => env('TENANT_KMS_VAULT_KEY', 'kaku-tenants'),
            'mount' => env('TENANT_KMS_VAULT_MOUNT', 'transit'),
            'namespace' => env('TENANT_KMS_VAULT_NAMESPACE'),
        ],
        'timeout' => (int) env('TENANT_KMS_TIMEOUT', 10),
    ],

    // Cifrado de los datos sensibles de cada cliente (documentos de identidad).
    'cipher' => 'aes-256-gcm',

    // Nombre de la variable de sesión de PostgreSQL que leen las políticas RLS.
    'pg_setting' => 'app.tenant_id',
];
