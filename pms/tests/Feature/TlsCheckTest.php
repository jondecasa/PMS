<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Certificados HTTPS bajo demanda (Docker): solo para el dominio central y los clientes que existen. */
class TlsCheckTest extends TestCase
{
    private function check(string $domain, string $ip = '127.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get('http://127.0.0.1:8081/_tls/permitido?domain='.urlencode($domain));
    }

    public function test_solo_autoriza_el_dominio_central_y_los_clientes_que_existen(): void
    {
        $this->makeTenantWithData('a');
        config(['cells.central_domain' => 'pms.test']);

        $this->check('pms.test')->assertOk();
        $this->check('a.pms.test')->assertOk();
        $this->check('A.PMS.TEST')->assertOk();
        $this->check('noexiste.pms.test')->assertNotFound();
        $this->check('x.a.pms.test')->assertNotFound();
        $this->check('evil.com')->assertNotFound();
        $this->check('a.pms.test.evil.com')->assertNotFound();
        $this->check('')->assertNotFound();
    }

    public function test_desde_fuera_de_la_maquina_no_responde(): void
    {
        $this->makeTenantWithData('a');
        config(['cells.central_domain' => 'pms.test']);

        $this->check('a.pms.test', '203.0.113.7')->assertNotFound();
    }
}
