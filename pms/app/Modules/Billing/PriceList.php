<?php

namespace App\Modules\Billing;

use InvalidArgumentException;

/**
 * Tarifa de suscripción: fijo + variable por unidad en tramos graduados,
 * con un suelo por unidad. Pura (sin base de datos): fácil de probar y de
 * usar en la web pública de precios, en la cuenta del cliente y al facturar.
 */
final class PriceList
{
    /**
     * @param  array<int, array{0: int|null, 1: string}>  $tiers
     */
    public function __construct(
        public readonly string $version,
        public readonly string $name,
        public readonly string $baseFee,
        public readonly string $floorPerUnit,
        public readonly array $tiers,
        public readonly string $annualDiscount,
        public readonly string $vatRate,
    ) {
        $this->validate();
    }

    public static function current(): self
    {
        return self::version(self::currentVersion());
    }

    /**
     * Versión vigente (la que contratan los clientes nuevos): la marcada en
     * el directorio o, si aún no hay tarifas guardadas, la de config/billing.php.
     */
    public static function currentVersion(): string
    {
        return StoredPriceList::where('is_current', true)->value('version') ?? config('billing.current');
    }

    public static function version(?string $version): self
    {
        $version ??= self::currentVersion();
        $c = StoredPriceList::find($version)?->definition()
            ?? config("billing.price_lists.{$version}")
            ?? throw new InvalidArgumentException("Tarifa {$version} desconocida.");

        return self::fromDefinition($version, $c);
    }

    /** Construye (y valida) una tarifa a partir de su definición, guardada o no. */
    public static function fromDefinition(string $version, array $c): self
    {
        $tiers = isset($c['linear']) ? self::linearTiers($c['linear']['first'], $c['linear']['last'], $c['linear']['until_unit']) : $c['tiers'];

        return new self($version, $c['name'], $c['base_fee'], $c['floor_per_unit'], $tiers, $c['annual_discount'], $c['vat_rate']);
    }

    /**
     * Escalado unidad a unidad: la 1.ª paga $first, cada siguiente un poco
     * menos en línea recta, hasta $last en la unidad $untilUnit; desde ahí,
     * todas $last. Cada precio se redondea a céntimos.
     *
     * Ej.: 10 € → 4 € hasta la 60: 10,00 · 9,90 · 9,80 · … · 4,10 · 4,00 · 4,00…
     *
     * @return array<int, array{0: int|null, 1: string}>
     */
    public static function linearTiers(string $first, string $last, int $untilUnit): array
    {
        if ($untilUnit < 2) {
            throw new InvalidArgumentException('El escalado necesita al menos 2 unidades.');
        }
        $step = ((float) $first - (float) $last) / ($untilUnit - 1);
        $tiers = [];
        for ($k = 1; $k < $untilUnit; $k++) {
            $tiers[] = [$k, number_format(round((float) $first - ($k - 1) * $step, 2), 2, '.', '')];
        }
        $tiers[] = [null, number_format((float) $last, 2, '.', '')]; // de la unidad $untilUnit en adelante

        return $tiers;
    }

    /**
     * Precio para N unidades.
     *
     * @param  'monthly'|'annual'  $cycle
     */
    public function quote(int $units, string $cycle = 'monthly'): Quote
    {
        if ($units < 0) {
            throw new InvalidArgumentException('El número de unidades no puede ser negativo.');
        }

        $lines = [];
        $variable = '0.00';
        $from = 1;
        foreach ($this->tiers as [$upTo, $price]) {
            if ($from > $units) {
                break;
            }
            $to = $upTo === null ? $units : min($upTo, $units);
            $count = $to - $from + 1;
            $subtotal = bcmul((string) $count, $price, 2);
            $lines[] = ['from' => $from, 'to' => $to, 'units' => $count, 'unit_price' => $price, 'subtotal' => $subtotal];
            $variable = bcadd($variable, $subtotal, 2);
            $from = $to + 1;
        }

        $monthly = bcadd($this->baseFee, $variable, 2);
        $months = $cycle === 'annual' ? 12 : 1;
        $gross = bcmul($monthly, (string) $months, 2);
        $discount = $cycle === 'annual' ? $this->round(bcmul($gross, $this->annualDiscount, 4)) : '0.00';
        $net = bcsub($gross, $discount, 2);
        $vat = $this->round(bcmul($net, bcdiv($this->vatRate, '100', 4), 4));

        return new Quote(
            priceList: $this->version,
            units: $units,
            cycle: $cycle,
            baseFee: $this->baseFee,
            lines: $lines,
            variable: $variable,
            monthly: $monthly,
            gross: $gross,
            discount: $discount,
            net: $net,
            vat: $vat,
            total: bcadd($net, $vat, 2),
            perUnit: $units > 0 ? $this->round(bcdiv($monthly, (string) $units, 4)) : null,
            variablePerUnit: $units > 0 ? $this->round(bcdiv($variable, (string) $units, 4)) : null,
        );
    }

    /** @return array<string, mixed> para la interfaz */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'name' => $this->name,
            'base_fee' => $this->baseFee,
            'floor_per_unit' => $this->floorPerUnit,
            'tiers' => array_map(fn ($t) => ['up_to' => $t[0], 'price' => $t[1]], $this->tiers),
            'annual_discount' => $this->annualDiscount,
            'vat_rate' => $this->vatRate,
        ];
    }

    /**
     * Reglas que garantizan el modelo: tramos crecientes que acaban sin
     * límite, precios que nunca suben y ninguno por debajo del suelo.
     */
    private function validate(): void
    {
        $previousLimit = 0;
        $previousPrice = null;
        foreach ($this->tiers as $i => [$upTo, $price]) {
            $last = $i === array_key_last($this->tiers);
            if ($last !== ($upTo === null)) {
                throw new InvalidArgumentException("Tarifa {$this->version}: solo el último tramo puede no tener límite, y debe tenerlo.");
            }
            if ($upTo !== null && $upTo <= $previousLimit) {
                throw new InvalidArgumentException("Tarifa {$this->version}: los límites de los tramos deben ser crecientes.");
            }
            if (bccomp($price, $this->floorPerUnit, 2) < 0) {
                throw new InvalidArgumentException("Tarifa {$this->version}: el tramo {$price} € está por debajo del suelo de {$this->floorPerUnit} €.");
            }
            if ($previousPrice !== null && bccomp($price, $previousPrice, 2) > 0) {
                throw new InvalidArgumentException("Tarifa {$this->version}: el precio por unidad no puede subir en tramos superiores.");
            }
            $previousLimit = $upTo ?? $previousLimit;
            $previousPrice = $price;
        }
    }

    private function round(string $v): string
    {
        return number_format(round((float) $v, 2), 2, '.', '');
    }
}
