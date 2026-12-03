<?php

namespace Tests\Unit;

use App\Modules\Billing\PriceList;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Modelo de suscripción: fijo + tramos graduados con suelo por unidad. */
class PriceListTest extends TestCase
{
    private function list(array $tiers = [[10, '6.00'], [30, '5.00'], [60, '4.50'], [null, '4.00']], string $floor = '4.00'): PriceList
    {
        return new PriceList('test', 'Test', '19.00', $floor, $tiers, '0.15', '21.00');
    }

    public function test_ejemplos_de_la_tarifa(): void
    {
        $p = $this->list();
        $cases = [0 => '19.00', 1 => '25.00', 8 => '67.00', 10 => '79.00', 11 => '84.00', 20 => '129.00', 40 => '224.00', 60 => '314.00', 100 => '474.00', 200 => '874.00'];
        foreach ($cases as $units => $monthly) {
            $this->assertSame($monthly, $p->quote($units)->monthly, "{$units} unidades");
        }
    }

    public function test_desglose_por_tramos(): void
    {
        $q = $this->list()->quote(40);

        $this->assertSame([
            ['from' => 1, 'to' => 10, 'units' => 10, 'unit_price' => '6.00', 'subtotal' => '60.00'],
            ['from' => 11, 'to' => 30, 'units' => 20, 'unit_price' => '5.00', 'subtotal' => '100.00'],
            ['from' => 31, 'to' => 40, 'units' => 10, 'unit_price' => '4.50', 'subtotal' => '45.00'],
        ], $q->lines);
        $this->assertSame('205.00', $q->variable);
        $this->assertSame('5.60', $q->perUnit);
    }

    public function test_mas_unidades_nunca_cuesta_menos_y_el_precio_medio_baja_sin_cruzar_el_suelo(): void
    {
        $p = $this->list();
        $prevTotal = '0';
        $prevPerUnit = null;
        for ($n = 1; $n <= 1000; $n++) {
            $q = $p->quote($n);
            $this->assertGreaterThanOrEqual(0, bccomp($q->monthly, $prevTotal, 2), "Con {$n} unidades la factura no puede bajar");
            $this->assertGreaterThanOrEqual(0, bccomp($q->variablePerUnit, '4.00', 2), "Con {$n} unidades el variable por unidad no puede bajar de 4 €");
            $this->assertGreaterThanOrEqual(0, bccomp($q->perUnit, '4.00', 2), "Con {$n} unidades el precio medio no puede bajar de 4 €");
            if ($prevPerUnit !== null) {
                $this->assertLessThanOrEqual(0, bccomp($q->perUnit, $prevPerUnit, 2), "Con {$n} unidades el precio medio no puede subir");
            }
            $prevTotal = $q->monthly;
            $prevPerUnit = $q->perUnit;
        }
    }

    public function test_pago_anual_con_descuento_e_iva(): void
    {
        $q = $this->list()->quote(8, 'annual');

        $this->assertSame('804.00', $q->gross);     // 67 × 12
        $this->assertSame('120.60', $q->discount);  // 15 %
        $this->assertSame('683.40', $q->net);
        $this->assertSame('143.51', $q->vat);       // 21 %
        $this->assertSame('826.91', $q->total);
    }

    public function test_escalado_lineal_habitacion_a_habitacion_de_10_a_4_euros(): void
    {
        $tiers = PriceList::linearTiers('10.00', '4.00', 60);
        $p = new PriceList('lineal', 'Lineal', '99.00', '4.00', $tiers, '0.15', '21.00');

        $this->assertSame([1, '10.00'], $tiers[0]);
        $this->assertSame([2, '9.90'], $tiers[1]);
        $this->assertSame([59, '4.10'], $tiers[58]);
        $this->assertSame([null, '4.00'], $tiers[59]); // la 60.ª y siguientes
        $this->assertCount(60, $tiers);

        $this->assertSame('109.00', $p->quote(1)->monthly);   // 99 + 10
        $this->assertSame('194.42', $p->quote(10)->monthly);
        $this->assertSame('519.00', $p->quote(60)->monthly);  // 99 + (10 + 4) / 2 × 60
        $this->assertSame('523.00', $p->quote(61)->monthly);  // la 61.ª, a 4 €
        $this->assertSame('679.00', $p->quote(100)->monthly);

        // Cada habitación nunca cuesta más que la anterior ni menos de 4 €.
        for ($n = 2; $n <= 300; $n++) {
            $marginal = bcsub($p->quote($n)->variable, $p->quote($n - 1)->variable, 2);
            $this->assertGreaterThanOrEqual(0, bccomp($marginal, '4.00', 2), "Habitación {$n}");
            $this->assertLessThanOrEqual(0, bccomp($marginal, '10.00', 2), "Habitación {$n}");
        }
    }

    public function test_rechaza_tramos_por_debajo_del_suelo(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->list([[10, '6.00'], [null, '3.50']]);
    }

    public function test_rechaza_precios_que_suben_con_el_volumen(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->list([[10, '5.00'], [null, '6.00']]);
    }

    public function test_el_ultimo_tramo_debe_ser_sin_limite(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->list([[10, '6.00'], [50, '5.00']]);
    }
}
