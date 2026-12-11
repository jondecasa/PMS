<?php

namespace Tests\Feature;

use App\Http\RouteNames;
use Tests\TestCase;

/** Rutas en inglés: los enlaces antiguos en español se redirigen a la ruta nueva. */
class LegacyPathsTest extends TestCase
{
    public function test_traduce_las_rutas_antiguas(): void
    {
        $this->assertSame('/settings/prices/seasons/abc', RouteNames::translate('configuracion/precios/temporadas/abc'));
        $this->assertSame('/platform/price-lists/v1/current', RouteNames::translate('plataforma/tarifas/v1/vigente'));
        $this->assertSame('/reservations/x/checkin-link', RouteNames::translate('reservas/x/enlace-checkin'));
        $this->assertSame('/pricing', RouteNames::translate('precios'));
        $this->assertNull(RouteNames::translate('settings/prices'));
        $this->assertNull(RouteNames::translate('booking-olivar'));
        $this->assertNull(RouteNames::translate(''));
    }

    public function test_los_enlaces_antiguos_redirigen_con_su_consulta(): void
    {
        $this->makeTenantWithData('a');
        $this->get('http://a.pms.test/encuesta/abc123')->assertStatus(301)->assertRedirect('/survey/abc123');
        $this->get('http://a.pms.test/pago/tok?x=1')->assertStatus(301)->assertRedirect('/pay/tok?x=1');
        $this->get('http://a.pms.test/configuracion?tab=equipo')->assertStatus(301)->assertRedirect('/settings?tab=equipo');
        $this->get('http://pms.test/aviso-legal')->assertStatus(301)->assertRedirect('/legal-notice');
    }

    public function test_los_formularios_no_se_redirigen(): void
    {
        $this->makeTenantWithData('a');
        $this->post('http://a.pms.test/reservas', [])->assertStatus(404);
    }

    public function test_ninguna_ruta_queda_en_espanol(): void
    {
        $spanish = array_keys(RouteNames::SEGMENTS);
        foreach (app('router')->getRoutes() as $route) {
            if ($route->uri() === 'pago/{token}/notificacion') {
                continue; // la notificación antigua de Redsys, a propósito
            }
            foreach (explode('/', $route->uri()) as $part) {
                $this->assertNotContains(preg_replace('/\..*$/', '', $part), $spanish, "Ruta en español: {$route->uri()}");
            }
        }
    }
}
