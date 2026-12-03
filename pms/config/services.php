<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Token compartido para la API interna directorio -> celdas.
    'cells' => [
        'internal_token' => env('CELL_INTERNAL_TOKEN'),
    ],

    // Cobro de la suscripción. Sin STRIPE_SECRET funciona en modo simulado.
    'stripe' => [
        'secret' => env('STRIPE_SECRET'),                 // sk_test_… / sk_live_…
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'), // whsec_… (cobro de la suscripción)
        'connect_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'), // whsec_… (cobros a huéspedes, Connect)
    ],

    // Channel manager. Sin CHANNEX_API_KEY funciona en modo simulado.
    'channex' => [
        'api_key' => env('CHANNEX_API_KEY'),
        'base_url' => env('CHANNEX_BASE_URL', 'https://staging.channex.io/api/v1'), // producción: https://app.channex.io/api/v1
        'webhook_secret' => env('CHANNEX_WEBHOOK_SECRET'), // valor de la cabecera X-Channex-Secret del webhook en Channex
        'horizon' => (int) env('CHANNEX_HORIZON_DAYS', 365),
    ],

];
