<?php

/*
| TicketBAI (Diputaciones Forales de Araba, Bizkaia y Gipuzkoa).
|
| Cada sociedad con domicilio fiscal en el País Vasco firma cada factura (XAdES)
| con su certificado y la remite a la hacienda foral de su territorio.
|
| "software" identifica a Kaku ante cada diputación: hay que darlo de alta en
| el registro de software garante de cada una, que asigna una licencia
| (LicenciaTBAI) por territorio.
*/

return [

    // simulated: firma y encadena de verdad, pero no envía (acepta con un código ficticio).
    // pruebas: entornos de pruebas de las diputaciones. produccion: envío real.
    'mode' => env('TICKETBAI_MODE', 'simulated'),

    'software' => [
        'licenses' => [
            'araba' => env('TICKETBAI_LICENSE_ARABA', 'PENDIENTE'),
            'bizkaia' => env('TICKETBAI_LICENSE_BIZKAIA', 'PENDIENTE'),
            'gipuzkoa' => env('TICKETBAI_LICENSE_GIPUZKOA', 'PENDIENTE'),
        ],
        'developer_tax_id' => env('TICKETBAI_DEVELOPER_NIF', env('VERIFACTU_PRODUCER_NIF', 'B00000000')),
        'name' => 'Kaku',
        'version' => env('TICKETBAI_SOFTWARE_VERSION', '0.1.0'),
    ],

    // Segundos de espera de cada envío.
    'timeout' => 20,

    'timezone' => 'Europe/Madrid',
];
