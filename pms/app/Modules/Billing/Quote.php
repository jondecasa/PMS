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

    /**
     * Líneas para mostrar o facturar: el escalado habitación a habitación
     * (líneas de 1 unidad seguidas) se agrupa en una sola.
     *
     * @return array<int, array{description: string, amount: string}>
     */
    public function displayLines(): array
    {
        $out = [['description' => 'Cuota fija mensual', 'amount' => $this->baseFee]];
        $group = null;
        $flush = function () use (&$group, &$out) {
            if ($group) {
                $out[] = [
                    'description' => $group['from'] === $group['to']
                        ? "Habitación {$group['from']}"
                        : "Habitaciones {$group['from']}–{$group['to']} (escalado de ".self::eur($group['first']).' a '.self::eur($group['last']).')',
                    'amount' => $group['sum'],
                ];
                $group = null;
            }
        };

        foreach ($this->lines as $l) {
            if ($l['units'] === 1) {
                $group ??= ['from' => $l['from'], 'first' => $l['unit_price'], 'sum' => '0'];
                $group['to'] = $l['to'];
                $group['last'] = $l['unit_price'];
                $group['sum'] = bcadd($group['sum'], $l['subtotal'], 2);

                continue;
            }
            $flush();
            $out[] = ['description' => "Habitaciones {$l['from']}–{$l['to']} ({$l['units']} × ".self::eur($l['unit_price']).')', 'amount' => $l['subtotal']];
        }
        $flush();

        return $out;
    }

    private static function eur(string $v): string
    {
        return number_format((float) $v, 2, ',', '.').' €';
    }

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
