<?php

/*
|--------------------------------------------------------------------------
| Suscripción del PMS (lo que paga cada cliente por usar el software)
|--------------------------------------------------------------------------
|
| Precio mensual = fijo por cuenta + variable por unidad (habitación,
| apartamento...) en TRAMOS GRADUADOS: cada unidad paga el precio de su
| tramo, como los tramos del IRPF. Así:
|   - añadir unidades nunca baja la factura total,
|   - el precio medio por unidad baja cuanto más grande es el cliente,
|   - ninguna unidad paga menos que el suelo (floor_per_unit).
|
| Las tarifas están versionadas: cada cliente conserva la versión con la
| que contrató. Para cambiar precios se añade una versión nueva y se marca
| como 'current'; las antiguas no se tocan.
|
| Importes en euros, sin IVA.
*/

return [

    'current' => '2026-12-v2',

    'price_lists' => [
        // Fijo de 99 € + escalado habitación a habitación: la 1.ª a 10 €, cada
        // una ~0,10 € menos (6 € repartidos en 59 pasos) hasta la 60.ª a 4 €,
        // y desde ahí todas a 4 € (suelo). En lugar de 60 tramos a mano, se
        // generan con 'linear'.
        '2026-12-v2' => [
            'name' => 'Tarifa diciembre 2026 (escalado 10 € → 4 €)',
            'currency' => 'EUR',
            'base_fee' => '99.00',
            'floor_per_unit' => '4.00',
            'linear' => ['first' => '10.00', 'last' => '4.00', 'until_unit' => 60],
            'annual_discount' => '0.15',
            'vat_rate' => '21.00',
        ],

        // Primera tarifa (sustituida antes de tener clientes reales; se conserva como histórico).
        '2026-12' => [
            'name' => 'Tarifa diciembre 2026',
            'currency' => 'EUR',
            'base_fee' => '19.00',          // fijo mensual por cuenta
            'floor_per_unit' => '4.00',     // ninguna unidad por debajo de esto
            // [hasta la unidad N (null = sin límite), precio por unidad y mes]
            'tiers' => [
                [10, '6.00'],
                [30, '5.00'],
                [60, '4.50'],
                [null, '4.00'],
            ],
            'annual_discount' => '0.15',    // pago anual: 15 % de descuento
            'vat_rate' => '21.00',
        ],
    ],
];
