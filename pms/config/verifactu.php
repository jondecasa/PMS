<?php

/*
| Verifactu (RD 1007/2023 y Orden HAC/1177/2024).
|
| "software" identifica al sistema informático de facturación (SIF) y a su
| fabricante: va en cada registro y en la declaración responsable. Hay que
| rellenarlo con los datos reales de la empresa que comercializa el PMS.
*/

return [

    // simulated: no se conecta a la AEAT (acepta los registros con un CSV ficticio).
    // aeat_test / aeat: pendiente de implementar el envío SOAP con certificado.
    'mode' => env('VERIFACTU_MODE', 'simulated'),

    // Cotejo de facturas por QR: pruebas (prewww2) o producción (www2).
    'qr_base_url' => env('VERIFACTU_QR_URL', 'https://prewww2.aeat.es/wlpl/TIKE-CONT/ValidarQR'),

    'software' => [
        'producer_name' => env('VERIFACTU_PRODUCER_NAME', 'PENDIENTE: razón social del fabricante'),
        'producer_tax_id' => env('VERIFACTU_PRODUCER_NIF', 'B00000000'),
        'name' => 'PMS Recepción',
        'id' => env('VERIFACTU_SOFTWARE_ID', 'PM'), // IdSistemaInformatico (2 caracteres)
        'version' => env('VERIFACTU_SOFTWARE_VERSION', '0.1.0'),
        'installation' => env('CELL_ID', 'cell-local-1'),
        'only_verifactu' => 'S',  // TipoUsoPosibleSoloVerifactu
        'multi_tenant' => 'S',    // TipoUsoPosibleMultiOT
        'multi_ot' => 'S',        // IndicadorMultiplesOT
    ],

    'timezone' => 'Europe/Madrid',
];
