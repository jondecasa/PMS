<?php

namespace App\Modules\Billing;

/** Presupuesto de suscripción para un número de unidades. Importes en euros con 2 decimales. */
final class Quote
{
    /**
     * @param  array<int, array{from: int, to: int, units: int, unit_price: string, subtotal: string}>  $lines
     */
    public function __construct(
        public readonly string $priceList,
        public readonly int $units,
        public readonly string $cycle,
        public readonly string $baseFee,
        public readonly array $lines,
        public readonly string $variable,   // parte variable mensual
        public readonly string $monthly,    // fijo + variable, mensual
        public readonly string $gross,      // del periodo (1 o 12 meses)
        public readonly string $discount,
        public readonly string $net,        // base imponible del periodo
        public readonly string $vat,
        public readonly string $total,
        public readonly ?string $perUnit,         // mensual total / unidades
        public readonly ?string $variablePerUnit, // variable / unidades (nunca < suelo)
    ) {}

    /** @return array<string, mixed> claves en snake_case, como el resto de la API y la interfaz */
    public function toArray(): array
    {
        return [
            'price_list' => $this->priceList,
            'units' => $this->units,
            'cycle' => $this->cycle,
            'base_fee' => $this->baseFee,
            'lines' => $this->lines,
            'variable' => $this->variable,
            'monthly' => $this->monthly,
            'gross' => $this->gross,
            'discount' => $this->discount,
            'net' => $this->net,
            'vat' => $this->vat,
            'total' => $this->total,
            'per_unit' => $this->perUnit,
            'variable_per_unit' => $this->variablePerUnit,
        ];
    }
}
