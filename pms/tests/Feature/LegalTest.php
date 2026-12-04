<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Aviso legal y política de privacidad del dominio central. */
class LegalTest extends TestCase
{
    private const URL = 'http://pms.test';

    private function owner(): void
    {
        config([
            'legal.name' => 'Kaku Software SL', 'legal.tax_id' => 'B12345678',
            'legal.address' => 'Calle Mayor 1, 28013 Madrid', 'legal.email' => 'privacidad@kaku.test',
        ]);
    }

    public function test_el_aviso_legal_muestra_los_datos_del_titular(): void
    {
        $this->owner();

        $this->get(self::URL.'/aviso-legal')->assertOk()->assertInertia(fn ($p) => $p->component('Central/Legal')
            ->where('page', 'notice')
            ->where('info.name', 'Kaku Software SL')
            ->where('info.tax_id', 'B12345678')
            ->where('info.email', 'privacidad@kaku.test')
            ->where('info.missing', []));
    }

    public function test_la_privacidad_explica_conservacion_y_cookies(): void
    {
        $this->owner();
        config(['legal.lead_retention_months' => 6, 'session.lifetime' => 90]);

        $this->get(self::URL.'/privacidad')->assertOk()->assertInertia(fn ($p) => $p->component('Central/Legal')
            ->where('page', 'privacy')
            ->where('retention_months', 6)
            ->where('session_minutes', 90)
            ->where('cookies.0', config('session.cookie'))
            ->where('cookies.1', 'XSRF-TOKEN'));
    }

    public function test_sin_datos_del_titular_avisa_de_lo_que_falta(): void
    {
        config([
            'legal.name' => null, 'legal.tax_id' => null, 'legal.address' => null, 'legal.email' => null,
            'sales.email' => null, 'billing.issuer.tenant' => 'no-existe',
        ]);

        $this->get(self::URL.'/aviso-legal')->assertOk()->assertInertia(fn ($p) => $p
            ->where('info.name', null)
            ->where('info.missing', ['name', 'tax_id', 'address', 'email']));
    }

    public function test_los_datos_de_relleno_de_la_demo_cuentan_como_vacios(): void
    {
        config(['legal.name' => 'PENDIENTE - Empresa del PMS SL', 'legal.tax_id' => 'B00000000', 'legal.address' => 'Calle 1', 'legal.email' => 'a@b.test']);

        $this->get(self::URL.'/privacidad')->assertInertia(fn ($p) => $p->where('info.missing', ['name', 'tax_id']));
    }

    public function test_la_portada_lleva_el_responsable_bajo_el_formulario(): void
    {
        $this->owner();

        $this->get(self::URL.'/')->assertInertia(fn ($p) => $p->where('legal_name', 'Kaku Software SL'));
    }
}
