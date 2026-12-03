<?php

namespace Tests\Unit;

use App\Modules\Payments\Providers\RedsysSignature as S;
use PHPUnit\Framework\TestCase;

/**
 * Firma de Redsys. Además de estas pruebas, la firma se validó contra el
 * entorno de pruebas real de Redsys (acepta la nuestra; rechaza una alterada
 * con SIS0042).
 */
class RedsysSignatureTest extends TestCase
{
    private const KEY = 'sq7HjrUOBfKmC576ILgskD5srU870gJ7'; // clave pública del entorno de pruebas

    private function params(array $over = []): string
    {
        return S::encodeParams($over + ['Ds_Order' => '2612031A2B3C', 'Ds_Amount' => '10000', 'Ds_Response' => '0000']);
    }

    public function test_la_firma_es_determinista_y_depende_del_pedido(): void
    {
        $p = $this->params();
        $this->assertSame(S::sign($p, '2612031A2B3C', self::KEY), S::sign($p, '2612031A2B3C', self::KEY));
        $this->assertNotSame(S::sign($p, '2612031A2B3C', self::KEY), S::sign($p, '2612031A2B3D', self::KEY));
        $this->assertSame(44, strlen(S::sign($p, '2612031A2B3C', self::KEY))); // 32 bytes en base64
    }

    public function test_verifica_una_notificacion_firmada_incluso_en_base64_url_safe(): void
    {
        $p = $this->params();
        $sig = S::sign($p, '2612031A2B3C', self::KEY);

        $this->assertTrue(S::verify($p, $sig, self::KEY));
        $this->assertTrue(S::verify($p, strtr($sig, '+/', '-_'), self::KEY));
    }

    public function test_rechaza_parametros_alterados_firma_ajena_o_clave_distinta(): void
    {
        $p = $this->params();
        $sig = S::sign($p, '2612031A2B3C', self::KEY);

        $this->assertFalse(S::verify($this->params(['Ds_Amount' => '1']), $sig, self::KEY));
        $this->assertFalse(S::verify($p, 'A'.substr($sig, 1), self::KEY));
        $this->assertFalse(S::verify($p, $sig, base64_encode(str_repeat('x', 24))));
        $this->assertFalse(S::verify(S::encodeParams(['Ds_Amount' => '1']), $sig, self::KEY)); // sin pedido
    }

    public function test_decodifica_los_parametros(): void
    {
        $this->assertSame('0000', S::decode($this->params())['Ds_Response']);
        $this->assertSame([], S::decode('no-es-base64-json'));
    }
}
