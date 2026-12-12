<?php

/*
| Verifactu (RD 1007/2023 y Orden HAC/1177/2024).
|
| "software" identifica al sistema informático de facturación (SIF) y a su
| fabricante: va en cada registro y en la declaración responsable. Hay que
| rellenarlo con los datos reales de la empresa que comercializa el PMS; en
| los modos reales no se envía nada hasta que lo estén.
|
| Servicio web (WSDL SistemaFacturacion, versión 1.0): SOAP 1.1 con el
| certificado de la sociedad en la conexión (TLS mutuo).
*/

$mode = env('VERIFACTU_MODE', 'simulated');

return [

    // simulated: no se conecta a la AEAT (acepta los registros con un CSV ficticio).
    // aeat_test: entorno de pruebas de la AEAT (prewww1 / prewww10).
    // aeat: producción (www1 / www10). Los registros tienen efectos fiscales.
    'mode' => $mode,

    // Remisión voluntaria VERI*FACTU. «seal»: para certificados de sello de
    // entidad (la AEAT los atiende en www10); el resto (personales y de
    // representante) van a www1. Se elige según el certificado de la sociedad.
    'endpoints' => [
        'aeat_test' => [
            'personal' => 'https://prewww1.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP',
            'seal' => 'https://prewww10.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP',
        ],
        'aeat' => [
            'personal' => 'https://www1.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP',
            'seal' => 'https://www10.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP',
        ],
    ],

    'timeout' => (int) env('VERIFACTU_TIMEOUT', 60),

    // Registros por envío: el máximo del esquema (RegFactuSistemaFacturacion).
    'batch' => 1000,

    // Segundos entre envíos si la AEAT aún no ha dicho otro (TiempoEsperaEnvio).
    'default_wait' => 60,

    // Cotejo de facturas por QR: pruebas (prewww2) o producción (www2).
    'qr_base_url' => env('VERIFACTU_QR_URL', $mode === 'aeat'
        ? 'https://www2.agenciatributaria.gob.es/wlpl/TIKE-CONT/ValidarQR'
        : 'https://prewww2.aeat.es/wlpl/TIKE-CONT/ValidarQR'),

    'software' => [
        'producer_name' => env('VERIFACTU_PRODUCER_NAME') ?: 'PENDIENTE: razón social del fabricante',
        'producer_tax_id' => env('VERIFACTU_PRODUCER_NIF') ?: 'B00000000',
        'name' => 'Kaku',
        'id' => env('VERIFACTU_SOFTWARE_ID', 'PM'), // IdSistemaInformatico (2 caracteres)
        'version' => env('VERIFACTU_SOFTWARE_VERSION') ?: '0.1.0',
        'installation' => env('CELL_ID', 'cell-local-1'),
        'only_verifactu' => 'S',  // TipoUsoPosibleSoloVerifactu
        'multi_tenant' => 'S',    // TipoUsoPosibleMultiOT
        'multi_ot' => 'S',        // IndicadorMultiplesOT
    ],

    'timezone' => 'Europe/Madrid',
];
