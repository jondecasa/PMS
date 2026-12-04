<?php

/*
| Datos del titular de la web para el aviso legal y la política de
| privacidad (LSSI-CE art. 10 y RGPD art. 13). Lo que quede vacío se toma de
| la sociedad emisora de la cuenta de la plataforma (la que factura las
| suscripciones). Si aun así falta algo, las páginas avisan de ello.
*/
return [
    'name' => env('LEGAL_NAME'),          // razón social
    'tax_id' => env('LEGAL_TAX_ID'),      // NIF
    'address' => env('LEGAL_ADDRESS'),    // domicilio completo
    'email' => env('LEGAL_EMAIL'),        // contacto y ejercicio de derechos
    'registry' => env('LEGAL_REGISTRY'),  // inscripción en el Registro Mercantil (opcional)

    // Fecha de la última revisión de los textos (cámbiala al modificarlos).
    'updated_at' => '2026-12-04',

    // Cuánto se guardan las peticiones de demo sin contratar (meses).
    'lead_retention_months' => 12,
];
