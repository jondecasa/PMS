<?php

namespace Tests\Feature;

use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Mail\CheckinLinkMail;
use App\Modules\Reservations\Models\Guest;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Check-in online del huésped: enlace secreto, privacidad y aprovechamiento en recepción. */
class GuestCheckinTest extends TestCase
{
    private array $a;
    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        // Llegada en sábado (3 a 9 días vista): noche de sábado (+20 %) y de domingo, 220 € cualquier día que se ejecute.
        $arrival = today()->addDays(3);
        while (! $arrival->isSaturday()) {
            $arrival = $arrival->addDay();
        }
        $this->r = $this->ctx()->run($this->a['tenant'], fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => $arrival->toDateString(),
            'departure' => $arrival->addDays(2)->toDateString(),
            'holder_name' => 'Emma Schneider',
            'holder_email' => 'emma@ejemplo.test',
            'holder_phone' => '+49 151 000000',
            'adults' => 2,
        ]));
    }

    private function url(string $slug, string $path): string
    {
        return "http://{$slug}.pms.test{$path}";
    }

    /** Genera el enlace desde recepción y devuelve el token. */
    private function token(bool $send = false): string
    {
        $res = $this->actingAs($this->a['user'])
            ->post($this->url('a', "/reservas/{$this->r->id}/enlace-checkin"), $send ? ['send' => 1] : [])
            ->assertSessionHas('checkin_link');

        return basename(session('checkin_link'));
    }

    private function payload(array $override = []): array
    {
        $g = fn (string $n) => [
            'first_name' => $n, 'last_name' => 'Schneider', 'document_type' => 'PASAPORTE', 'document_number' => 'C4K7M2P91',
            'nationality' => 'DE', 'birth_date' => '1992-08-21', 'document_issued_at' => '2022-09-14', 'sex' => 'F',
            'address' => 'Hauptstraße 5', 'postal_code' => '10115', 'country' => 'DE', 'municipality_name' => 'Berlin', 'email' => 'emma@example.com',
        ];

        return $override + ['guests' => [$g('Emma'), $g('Lena')], 'eta' => '18:00-20:00', 'signed' => true, 'consent' => true];
    }

    public function test_el_enlace_se_envia_por_email_al_titular(): void
    {
        Mail::fake();
        $token = $this->token(send: true);

        Mail::assertSent(CheckinLinkMail::class, fn ($m) => $m->hasTo('emma@ejemplo.test') && str_contains($m->url, $token));
        $this->ctx()->run($this->a['tenant'], fn () => $this->assertNotNull($this->r->fresh()->checkin_link_sent_at));
    }

    public function test_solo_se_guarda_el_hash_del_token(): void
    {
        $token = $this->token();

        $stored = $this->ctx()->run($this->a['tenant'], fn () => DB::table('reservations')->where('id', $this->r->id)->value('checkin_token_hash'));
        $this->assertSame(hash('sha256', $token), $stored);
        $this->assertStringNotContainsString($token, (string) $stored);
    }

    public function test_la_pagina_del_huesped_no_muestra_datos_personales(): void
    {
        $token = $this->token();

        $res = $this->get($this->url('a', "/checkin/{$token}"))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GuestCheckin')
                ->where('reservation.first_name', 'Emma')
                ->where('reservation.adults', 2)
                ->missing('reservation.holder_email')
                ->missing('reservation.id'));

        $html = $res->getContent();
        $this->assertStringNotContainsString('emma@ejemplo.test', $html);
        $this->assertStringNotContainsString('+49 151', $html);
        $this->assertStringNotContainsString('Schneider', $html);
    }

    public function test_un_token_falso_o_de_otro_cliente_no_sirve(): void
    {
        $token = $this->token();
        $this->makeTenantWithData('b');

        $this->get($this->url('a', '/checkin/'.str_repeat('x', 48)))->assertNotFound();
        $this->get($this->url('b', "/checkin/{$token}"))->assertNotFound(); // el token de A en el subdominio de B
    }

    public function test_generar_un_enlace_nuevo_anula_el_anterior(): void
    {
        $old = $this->token();
        $new = $this->token();

        $this->get($this->url('a', "/checkin/{$old}"))->assertNotFound();
        $this->get($this->url('a', "/checkin/{$new}"))->assertOk();
    }

    public function test_el_enlace_caduca_tras_la_salida_o_si_se_cancela(): void
    {
        $token = $this->token();

        $this->travelTo($this->r->departure->addDay());
        $this->get($this->url('a', "/checkin/{$token}"))->assertNotFound();
        $this->travelBack();

        $this->ctx()->run($this->a['tenant'], fn () => $this->r->fresh()->forceFill(['status' => Reservation::CANCELLED])->save());
        $this->get($this->url('a', "/checkin/{$token}"))->assertNotFound();
    }

    public function test_el_huesped_completa_su_check_in_y_los_documentos_quedan_cifrados(): void
    {
        $token = $this->token();

        $this->post($this->url('a', "/checkin/{$token}"), $this->payload())->assertRedirect()->assertSessionHasNoErrors();

        $this->ctx()->run($this->a['tenant'], function () {
            $r = $this->r->fresh();
            $this->assertNotNull($r->online_checkin_at);
            $this->assertNotNull($r->signed_at);
            $this->assertSame('18:00-20:00', $r->eta);
            $this->assertSame(Reservation::CONFIRMED, $r->status); // la llegada la confirma recepción
            $this->assertSame(2, Guest::where('reservation_id', $r->id)->count());

            $raw = DB::table('guests')->where('reservation_id', $r->id)->value('document_number');
            $this->assertStringNotContainsString('C4K7M2P91', $raw);
        });
    }

    public function test_no_se_puede_enviar_dos_veces_ni_mas_huespedes_de_la_cuenta(): void
    {
        $token = $this->token();
        $three = $this->payload();
        $three['guests'][] = $three['guests'][0];

        $this->post($this->url('a', "/checkin/{$token}"), $three)->assertSessionHasErrors('guests');
        $this->post($this->url('a', "/checkin/{$token}"), $this->payload())->assertSessionHasNoErrors();
        $this->post($this->url('a', "/checkin/{$token}"), $this->payload())->assertSessionHas('error');
    }

    public function test_exige_firma_y_conformidad(): void
    {
        $token = $this->token();

        $this->post($this->url('a', "/checkin/{$token}"), $this->payload(['signed' => false, 'consent' => false]))
            ->assertSessionHasErrors(['signed', 'consent']);
    }

    public function test_recepcion_recupera_los_datos_descifrados_para_revisarlos(): void
    {
        $token = $this->token();
        $this->post($this->url('a', "/checkin/{$token}"), $this->payload());

        $this->actingAs($this->a['user'])->getJson($this->url('a', "/reservas/{$this->r->id}/huespedes"))
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.document_number', 'C4K7M2P91')
            ->assertJsonPath('0.birth_date', '1992-08-21');

        // Otro cliente no puede pedirlos ni con el id.
        $b = $this->makeTenantWithData('b');
        $this->actingAs($b['user'])->getJson($this->url('b', "/reservas/{$this->r->id}/huespedes"))->assertNotFound();
    }

    public function test_sin_sesion_no_se_pueden_pedir_los_datos_de_los_huespedes(): void
    {
        $this->getJson($this->url('a', "/reservas/{$this->r->id}/huespedes"))->assertUnauthorized();
    }

    private function product(string $name, string $pricing = 'unit', bool $online = true): \App\Modules\Products\Models\Product
    {
        return $this->ctx()->run($this->a['tenant'], fn () => \App\Modules\Products\Models\Product::create([
            'property_id' => $this->a['property']->id, 'name' => $name, 'category' => 'otros', 'price' => '12.00', 'pricing' => $pricing, 'online' => $online,
        ]));
    }

    public function test_el_huesped_anade_extras_antes_de_llegar(): void
    {
        $desayuno = $this->product('Desayuno', 'person_night');
        $parking = $this->product('Parking', 'night');
        $this->product('Minibar', 'unit', false); // no se vende online
        $token = $this->token();

        // Ofrece los extras de la web con su importe para esta estancia (2 noches, 2 personas).
        $this->get($this->url('a', "/checkin/{$token}"))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('extras', 2)->where('extras.0.name', 'Desayuno')->where('extras.0.amount', '48.00')->where('extras.1.amount', '24.00')
            ->where('reservation.balance', '220.00')->where('can_pay', false));

        // Solo se cargan los ofrecidos; un id ajeno se ignora.
        $this->post($this->url('a', "/checkin/{$token}"), $this->payload(['extras' => [$desayuno->id, (string) \Illuminate\Support\Str::uuid()]]))
            ->assertSessionHasNoErrors();
        $this->ctx()->run($this->a['tenant'], function () use ($desayuno) {
            $charges = \App\Modules\Reservations\Models\Charge::where('reservation_id', $this->r->id)->whereNotNull('product_id')->get();
            $this->assertSame([$desayuno->id], $charges->pluck('product_id')->all());
            $this->assertSame('4.00', number_format((float) $charges[0]->quantity, 2));
            $this->assertSame('48.00', number_format((float) $this->r->fresh()->extras, 2));
        });

        // Completado: ya no ofrece extras y muestra lo pendiente (estancia, tasa turística y extras).
        $this->get($this->url('a', "/checkin/{$token}"))->assertInertia(fn (Assert $p) => $p
            ->has('extras', 0)->where('reservation.completed', true)->where('reservation.balance', '268.00'));
    }

    public function test_el_huesped_paga_lo_pendiente_desde_el_check_in(): void
    {
        $token = $this->token();
        $this->post($this->url('a', "/checkin/{$token}"), $this->payload())->assertSessionHasNoErrors();

        // Sin cuenta de cobro: no se puede pagar online.
        $this->post($this->url('a', "/checkin/{$token}/pagar"))->assertSessionHasErrors('pay');

        $this->actingAs($this->a['user'])->put($this->url('a', "/configuracion/cobros/{$this->a['property']->legal_entity_id}/redsys"), ['use_test' => true])
            ->assertSessionHasNoErrors();
        auth()->logout();
        $this->get($this->url('a', "/checkin/{$token}"))->assertInertia(fn (Assert $p) => $p->where('can_pay', true));

        $res = $this->post($this->url('a', "/checkin/{$token}/pagar"), [], ['X-Inertia' => 'true']);
        $res->assertStatus(409);
        $this->assertMatchesRegularExpression('#/pago/[A-Za-z0-9]{48}$#', $res->headers->get('X-Inertia-Location'));
        $this->ctx()->run($this->a['tenant'], function () {
            $p = \App\Modules\Payments\Models\GuestPayment::where('reservation_id', $this->r->id)->sole();
            $this->assertSame(['charge', '220.00', 'pending'], [$p->kind, number_format((float) $p->amount, 2, '.', ''), $p->status]);
        });

        // Un token falso no paga nada.
        $this->post($this->url('a', '/checkin/'.str_repeat('x', 48).'/pagar'))->assertNotFound();
    }
}
