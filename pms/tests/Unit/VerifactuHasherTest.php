<?php

namespace Tests\Unit;

use App\Modules\Invoicing\Verifactu\Hasher;
use PHPUnit\Framework\TestCase;

/**
 * La huella debe coincidir bit a bit con la de la AEAT. Vectores de los
 * ejemplos de la especificación técnica de generación de la huella.
 */
class VerifactuHasherTest extends TestCase
{
    public function test_primer_registro_de_alta(): void
    {
        $input = Hasher::altaInput('89890001K', '12345678/G33', '01-01-2024', 'F1', '12.35', '123.45', null, '2024-01-01T19:20:30+01:00');

        $this->assertSame('IDEmisorFactura=89890001K&NumSerieFactura=12345678/G33&FechaExpedicionFactura=01-01-2024&TipoFactura=F1&CuotaTotal=12.35&ImporteTotal=123.45&Huella=&FechaHoraHusoGenRegistro=2024-01-01T19:20:30+01:00', $input);
        $this->assertSame('3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60', Hasher::hash($input));
    }

    public function test_alta_encadenada_con_el_anterior(): void
    {
        $input = Hasher::altaInput('89890001K', '12345679/G34', '01-01-2024', 'F1', '12.35', '123.45',
            '3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60', '2024-01-01T19:20:35+01:00');

        $this->assertSame('F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97', Hasher::hash($input));
    }

    public function test_registro_de_anulacion(): void
    {
        $input = Hasher::anulacionInput('89890001K', '12345679/G34', '01-01-2024',
            'F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97', '2024-01-01T19:20:40+01:00');

        $this->assertSame('177547C0D57AC74748561D054A9CEC14B4C4EA23D1BEFD6F2E69E3A388F90C68', Hasher::hash($input));
    }

    public function test_los_valores_se_recortan(): void
    {
        $a = Hasher::altaInput(' 89890001K ', '12345678/G33 ', '01-01-2024', 'F1', '12.35', '123.45', null, '2024-01-01T19:20:30+01:00');

        $this->assertSame('3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60', Hasher::hash($a));
    }
}
