<?php

/*
| SES.Hospedajes (Ministerio del Interior): parte de viajeros, RD 933/2021.
|
| Servicio web "Servicio de Comunicación Hospedajes", especificación v3.1.2
| (17/09/2024). SOAP con autenticación HTTP básica: cada sociedad (arrendador)
| tiene su código de arrendador y su usuario del servicio web, que se obtienen
| al registrarse en la sede del Ministerio.
*/

return [

    // simulated: genera y valida el parte, pero no lo envía (acuse ficticio).
    // pruebas: entorno de pruebas del Ministerio. produccion: envío real.
    'mode' => env('SES_MODE', 'simulated'),

    'endpoints' => [
        'pruebas' => 'https://hospedajes.pre-ses.mir.es/hospedajes-web/ws/v1/comunicacion',
        'produccion' => 'https://hospedajes.ses.mir.es/hospedajes-web/ws/v1/comunicacion',
    ],

    // Nombre del aplicativo cliente que lanza la petición (cabecera "aplicacion", máx. 50).
    'application' => env('SES_APPLICATION', 'Kaku PMS'),

    // Certificados de confianza para el túnel TLS (la especificación pide importar
    // el del Ministerio en el almacén del cliente). null = los del sistema.
    'ca_bundle' => env('SES_CA_BUNDLE'),

    'timeout' => 30,

    // Consulta del resultado de un lote: cada cuánto y cuántas veces.
    'check_delay' => 60,
    'check_attempts' => 10,
];
