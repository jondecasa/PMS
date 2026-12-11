<?php

namespace Tests\Feature;

use App\Modules\Billing\PriceList;
use App\Modules\Sales\DemoRequestMail;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Portada de ventas del dominio central y su formulario de demo. */
class LandingTest extends TestCase
{
    private const URL = 'http://pms.test';

    private function lead(array $over = []): array
    {
        return $over + [
            'name' => 'Marta Gil', 'email' => 'marta@hostal.test', 'phone' => '600000000', 'property' => 'Hostal Gil',
            'type' => 'hostal', 'units' => '14', 'message' => 'Quiero ver el channel manager.', 'privacy' => true,
        ];
    }

    public function test_la_portada_ensena_los_precios_de_la_tarifa_vigente(): void
    {
        $list = PriceList::current();

        $this->get(self::URL.'/')->assertOk()->assertInertia(fn ($p) => $p->component('Central/Landing')
            ->where('price_list.version', $list->version)
            ->where('examples.0.units', 5)
            ->where('examples.0.monthly', $list->quote(5)->monthly)
            ->where('examples.0.per_unit', $list->quote(5)->perUnit));
    }

    public function test_la_entrada_de_clientes_pasa_a_entrar(): void
    {
        $this->get(self::URL.'/sign-in')->assertOk()->assertInertia(fn ($p) => $p->component('Central/Login'));
        $this->post(self::URL.'/sign-in', ['slug' => ''])->assertSessionHasErrors('slug');
    }

    public function test_la_peticion_de_demo_llega_a_ventas_con_responder_al_interesado(): void
    {
        Mail::fake();
        config(['sales.email' => 'ventas@kaku.test']);

        $this->post(self::URL.'/demo', $this->lead())->assertSessionHasNoErrors()->assertSessionHas('demo_sent', true);

        Mail::assertSent(DemoRequestMail::class, function (DemoRequestMail $m) {
            $text = $m->render();

            return $m->hasTo('ventas@kaku.test') && $m->hasReplyTo('marta@hostal.test')
                && str_contains($text, 'Hostal Gil') && str_contains($text, 'Hostal o pensión')
                && str_contains($text, '14') && str_contains($text, 'channel manager');
        });
    }

    public function test_sin_datos_o_sin_permiso_no_se_envia(): void
    {
        Mail::fake();

        $this->post(self::URL.'/demo', $this->lead(['name' => '', 'email' => 'no-es-un-email', 'privacy' => false, 'type' => 'castillo']))
            ->assertSessionHasErrors(['name', 'email', 'privacy', 'type']);

        Mail::assertNothingSent();
    }

    public function test_un_robot_que_rellena_el_campo_trampa_no_envia_nada(): void
    {
        Mail::fake();

        $this->post(self::URL.'/demo', $this->lead(['website' => 'http://spam.test']))->assertSessionHas('demo_sent', true);

        Mail::assertNothingSent();
    }
}
