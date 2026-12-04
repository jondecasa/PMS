<?php

namespace Tests\Feature;

use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Reservations\Jobs\SendTravellerReport;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\SesClient;
use App\Modules\Ses\TravellerReport;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Parte de viajeros a SES.Hospedajes (especificación v3.1.2 del Ministerio
 * del Interior): XML, envío SOAP, consulta del lote y reenvío tras un rechazo.
 */
class SesHospedajesTest extends TestCase
{
    private const ENDPOINT = 'https://hospedajes.pre-ses.mir.es/hospedajes-web/ws/v1/comunicacion';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    /** @return array<string, mixed> */
    private function adult(array $over = []): array
    {
        return $over + [
            'first_name' => 'Juan', 'last_name' => 'García', 'second_last_name' => 'López', 'document_type' => 'DNI',
            'document_number' => '12345678Z', 'document_support' => 'BAA123456', 'nationality' => 'ES', 'birth_date' => '1980-01-01',
            'sex' => 'M', 'address' => 'C/ Serrano 127', 'postal_code' => '28001', 'country' => 'ES', 'municipality_code' => '28079',
            'phone' => '666666666', 'email' => 'juan@example.com',
        ];
    }

    /** @return array<string, mixed> */
    private function child(array $over = []): array
    {
        return $over + [
            'first_name' => 'Pedro', 'last_name' => 'García', 'second_last_name' => 'Fernández', 'document_type' => 'DNI',
            'nationality' => 'ES', 'birth_date' => '2018-01-01', 'sex' => 'M', 'address' => 'C/ Serrano 127',
            'postal_code' => '28001', 'country' => 'ES', 'municipality_code' => '28079', 'kinship' => 'HJ',
        ];
    }

    /** Reserva en casa con sus huéspedes, sin pasar por la cola. */
    private function checkedIn(array $guests, array $over = []): Reservation
    {
        return $this->as(function () use ($guests, $over) {
            $r = $this->a['reservation'];
            app(\App\Modules\Reservations\Actions\FrontDesk::class)->storeGuests($r, $guests);
            $r->forceFill($over + ['status' => Reservation::CHECKED_IN, 'checked_in_at' => '2027-03-01 18:30:00', 'ses_status' => 'queued'])->save();

            return $r->fresh(['guests', 'property.legalEntity']);
        });
    }

    private function useRealService(): void
    {
        config(['ses.mode' => 'pruebas']);
        $this->as(function () {
            $this->a['property']->update(['ses_establishment_code' => '1234567890']);
            $this->a['property']->legalEntity->update(['ses_landlord_code' => '0000000001', 'ses_ws_user' => 'B12345678WS', 'ses_ws_password' => 'secreta']);
        });
    }

    private static function soap(string $body): string
    {
        return '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Header/><SOAP-ENV:Body>'
            .'<ns3:comunicacionResponse xmlns:ns3="http://www.soap.servicios.hospedajes.mir.es/comunicacion">'.$body
            .'</ns3:comunicacionResponse></SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    private static function lotResponse(int $state, string $result): string
    {
        return self::soap('<respuesta><codigo>0</codigo><descripcion>Ok</descripcion></respuesta><resultado>'
            .'<lote>11111111-1111-1111-1111-111111111111</lote><tipoComunicacion>PV</tipoComunicacion><tipoOperacion>A</tipoOperacion>'
            ."<codigoEstado>{$state}</codigoEstado><descEstado>Estado {$state}</descEstado>"
            ."<resultadoComunicaciones><resultadoComunicacion><orden>1</orden>{$result}</resultadoComunicacion></resultadoComunicaciones>"
            .'</resultado>');
    }

    public function test_el_xml_del_parte_sigue_la_especificacion(): void
    {
        $r = $this->checkedIn([$this->adult(), $this->child()]);
        $this->as(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->pay($r, '300.00', 'cash'));
        $this->as(fn () => $r->property->update(['ses_establishment_code' => '1234567890']));
        $xml = $this->as(fn () => app(TravellerReport::class)->xml($r->fresh(['guests', 'property'])));

        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $xp = new DOMXPath($doc);
        $v = fn (string $path) => $xp->query($path)->item(0)?->textContent;

        $this->assertSame(TravellerReport::NAMESPACE, $doc->documentElement->namespaceURI);
        $this->assertSame('1234567890', $v('/*/solicitud/codigoEstablecimiento'));
        $this->assertSame($r->code, $v('//contrato/referencia'));
        $this->assertSame('2027-03-01T18:30:00', $v('//contrato/fechaEntrada'));
        $this->assertSame('2027-03-04T00:00:00', $v('//contrato/fechaSalida'));
        $this->assertSame('2', $v('//contrato/numPersonas'));
        $this->assertSame('EFECT', $v('//contrato/pago/tipoPago'));

        $this->assertSame(['VI', 'Juan', 'García', 'López', 'NIF', '12345678Z', 'BAA123456', '1980-01-01', 'ESP', 'H'], [
            $v('//persona[1]/rol'), $v('//persona[1]/nombre'), $v('//persona[1]/apellido1'), $v('//persona[1]/apellido2'),
            $v('//persona[1]/tipoDocumento'), $v('//persona[1]/numeroDocumento'), $v('//persona[1]/soporteDocumento'),
            $v('//persona[1]/fechaNacimiento'), $v('//persona[1]/nacionalidad'), $v('//persona[1]/sexo'),
        ]);
        $this->assertSame('28079', $v('//persona[1]/direccion/codigoMunicipio'));
        $this->assertSame('ESP', $v('//persona[1]/direccion/pais'));
        $this->assertNull($v('//persona[1]/parentesco'));

        // El menor: sin documento, con parentesco y el contacto del adulto.
        $this->assertNull($v('//persona[2]/numeroDocumento'));
        $this->assertSame('HJ', $v('//persona[2]/parentesco'));
        $this->assertSame('666666666', $v('//persona[2]/telefono'));
    }

    public function test_el_tipo_de_pago_sale_de_la_forma_de_cobro(): void
    {
        $r = $this->checkedIn([$this->adult()]);
        $type = fn () => $this->as(fn () => app(TravellerReport::class)->paymentType($r->fresh()));
        $pay = fn (string $amount, string $method) => $this->as(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->pay($r->fresh(), $amount, $method));

        $this->assertSame('DESTI', $type());
        $pay('50.00', 'cash');
        $pay('200.00', 'transfer');
        $this->assertSame('TRANS', $type());
        // Una devolución resta: lo que más suma pasa a ser el efectivo.
        $pay('-180.00', 'transfer');
        $this->assertSame('EFECT', $type());
        $pay('100.00', 'online');
        $this->assertSame('TARJT', $type());
    }

    public function test_pago_por_plataforma_y_domicilio_extranjero(): void
    {
        $r = $this->checkedIn([$this->adult([
            'document_type' => 'PASAPORTE', 'document_number' => 'C4K7M2P91', 'second_last_name' => null, 'document_support' => null,
            'last_name' => 'Schneider', 'nationality' => 'DE', 'sex' => 'F', 'address' => 'Hauptstraße 5', 'postal_code' => '10115',
            'country' => 'DE', 'municipality_code' => null, 'municipality_name' => 'Berlin',
        ])], ['channel' => 'booking', 'ota_collects' => true]);
        $xml = $this->as(fn () => app(TravellerReport::class)->xml($r));

        $this->assertStringContainsString('<tipoPago>PLATF</tipoPago>', $xml);
        $this->assertStringContainsString('<tipoDocumento>PAS</tipoDocumento>', $xml);
        $this->assertStringContainsString('<sexo>M</sexo>', $xml); // mujer
        $this->assertStringContainsString('<nombreMunicipio>Berlin</nombreMunicipio>', $xml);
        $this->assertStringContainsString('<pais>DEU</pais>', $xml);
        $this->assertStringNotContainsString('soporteDocumento', $xml);
        $this->assertStringNotContainsString('codigoMunicipio', $xml);
    }

    public function test_quien_cobra_la_reserva_de_ota_decide_el_tipo_de_pago(): void
    {
        $r = $this->checkedIn([$this->adult()]);
        $type = fn (array $set) => $this->as(function () use ($r, $set) {
            $r->forceFill($set)->save();

            return app(TravellerReport::class)->paymentType($r->fresh());
        });

        // Booking.com: si no se sabe o lo cobra el alojamiento, en destino; si lo cobra el canal, plataforma.
        $this->assertSame('DESTI', $type(['channel' => 'booking', 'ota_collects' => null]));
        $this->assertSame('DESTI', $type(['channel' => 'booking', 'ota_collects' => false]));
        $this->assertSame('PLATF', $type(['channel' => 'booking', 'ota_collects' => true]));
        // Airbnb y Expedia cobran ellos salvo que Channex diga lo contrario.
        $this->assertSame('PLATF', $type(['channel' => 'airbnb', 'ota_collects' => null]));
        $this->assertSame('DESTI', $type(['channel' => 'expedia', 'ota_collects' => false]));
        // Una de Booking cobrada en recepción declara cómo se cobró.
        $this->as(fn () => app(\App\Modules\Reservations\Actions\FrontDesk::class)->pay($r->fresh(), '90.00', 'card'));
        $this->assertSame('TARJT', $type(['channel' => 'booking', 'ota_collects' => false]));
    }

    public function test_los_partes_sin_respuesta_se_vuelven_a_consultar(): void
    {
        $this->useRealService();
        Http::fake([self::ENDPOINT => Http::response(self::lotResponse(1, '<codigoComunicacion>33333333-3333-3333-3333-333333333333</codigoComunicacion>'))]);
        $r = $this->checkedIn([$this->adult()], [
            'ses_status' => 'submitted', 'ses_lot' => '11111111-1111-1111-1111-111111111111',
            'ses_submitted_at' => now()->subHours(3), 'ses_error' => 'El Ministerio todavía no ha procesado el envío.',
        ]);
        // Uno recién enviado lo sigue su propio job: no se toca.
        $recent = $this->as(function () {
            $x = app(\App\Modules\Reservations\Actions\CreateReservation::class)->handle([
                'unit_id' => $this->a['units'][1]->id, 'arrival' => '2027-05-01', 'departure' => '2027-05-03', 'holder_name' => 'Otro',
            ]);
            $x->forceFill(['status' => Reservation::CHECKED_IN, 'ses_status' => 'submitted', 'ses_lot' => '44444444-4444-4444-4444-444444444444', 'ses_submitted_at' => now()])->save();

            return $x;
        });

        $this->artisan('ses:check')->assertSuccessful();

        $r = $this->as(fn () => $r->fresh());
        $this->assertSame('sent', $r->ses_status);
        $this->assertSame('33333333-3333-3333-3333-333333333333', $r->ses_reference);
        $this->assertNull($r->ses_error);
        $this->assertSame('submitted', $this->as(fn () => $recent->fresh()->ses_status));
        $this->assertCount(1, Http::recorded());
    }

    public function test_el_quien_cobra_de_channex_se_guarda_en_la_reserva(): void
    {
        $collects = new \ReflectionMethod(\App\Modules\Channels\BookingImporter::class, 'otaCollects');
        $importer = app(\App\Modules\Channels\BookingImporter::class);
        $this->assertTrue($collects->invoke($importer, ['payment_collect' => 'ota']));
        $this->assertFalse($collects->invoke($importer, ['payment_collect' => 'property']));
        $this->assertNull($collects->invoke($importer, []));
    }

    public function test_envia_el_parte_y_guarda_el_codigo_de_comunicacion(): void
    {
        $this->useRealService();
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(self::soap('<respuesta><codigoRetorno>0</codigoRetorno><descripcion>Ok</descripcion><lote>11111111-1111-1111-1111-111111111111</lote></respuesta>'))
            ->push(self::lotResponse(1, '<codigoComunicacion>22222222-2222-2222-2222-222222222222</codigoComunicacion>')),
        ]);
        $r = $this->checkedIn([$this->adult()]);

        $this->as(function () use ($r) { SendTravellerReport::dispatch($r->id); });

        $r = $this->as(fn () => $r->fresh());
        $this->assertSame('sent', $r->ses_status);
        $this->assertSame('22222222-2222-2222-2222-222222222222', $r->ses_reference);
        $this->assertSame('11111111-1111-1111-1111-111111111111', $r->ses_lot);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
        $this->assertCount(2, $sent);
        /** @var Request $alta */
        $alta = $sent[0];
        $this->assertSame('Basic '.base64_encode('B12345678WS:secreta'), $alta->header('Authorization')[0]);
        $this->assertStringContainsString('<codigoArrendador>0000000001</codigoArrendador>', $alta->body());
        $this->assertStringContainsString('<tipoOperacion>A</tipoOperacion><tipoComunicacion>PV</tipoComunicacion>', $alta->body());
        preg_match('#<solicitud>(.+)</solicitud>#', $alta->body(), $m);
        $this->assertStringContainsString('<numeroDocumento>12345678Z</numeroDocumento>', SesClient::unpack($m[1]));
        $this->assertStringContainsString('<tipoOperacion>C</tipoOperacion>', $sent[1]->body());
    }

    public function test_un_rechazo_del_ministerio_queda_con_su_motivo_y_se_reenvia_corregido(): void
    {
        $this->useRealService();
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(self::soap('<respuesta><codigoRetorno>0</codigoRetorno><descripcion>Ok</descripcion><lote>11111111-1111-1111-1111-111111111111</lote></respuesta>'))
            ->push(self::lotResponse(6, '<tipoError>10130</tipoError><error>Valor incorrecto para el campo: soporteDocumento</error>'))
            ->push(self::soap('<respuesta><codigoRetorno>0</codigoRetorno><descripcion>Ok</descripcion><lote>33333333-3333-3333-3333-333333333333</lote></respuesta>'))
            ->push(self::lotResponse(1, '<codigoComunicacion>44444444-4444-4444-4444-444444444444</codigoComunicacion>')),
        ]);
        $r = $this->checkedIn([$this->adult(['document_support' => 'MAL'])]);
        $this->as(function () use ($r) { SendTravellerReport::dispatch($r->id); });

        $failed = $this->as(fn () => $r->fresh());
        $this->assertSame('failed', $failed->ses_status);
        $this->assertSame('10130: Valor incorrecto para el campo: soporteDocumento', $failed->ses_error);

        $this->actingAs($this->a['user'])
            ->post($this->url("/reservas/{$r->id}/parte-ses"), ['guests' => [$this->adult()]])
            ->assertSessionHas('success');

        $this->as(function () use ($r) {
            $sent = $r->fresh('guests');
            $this->assertSame('sent', $sent->ses_status);
            $this->assertSame('44444444-4444-4444-4444-444444444444', $sent->ses_reference);
            $this->assertNull($sent->ses_error);
            $this->assertSame('BAA123456', $sent->guests->first()->document_support);
        });
    }

    public function test_con_datos_incompletos_no_se_envia_y_dice_que_falta(): void
    {
        $this->useRealService();
        Http::fake();
        // Huésped registrado antes de pedirse el domicilio.
        $r = $this->checkedIn([$this->adult(['address' => null, 'postal_code' => null, 'document_support' => null])]);

        $this->as(function () use ($r) { SendTravellerReport::dispatch($r->id); });

        $r = $this->as(fn () => $r->fresh());
        $this->assertSame('failed', $r->ses_status);
        $this->assertStringContainsString('número de soporte del documento', $r->ses_error);
        $this->assertStringContainsString('domicilio', $r->ses_error);
        Http::assertNothingSent();
    }

    public function test_sin_credenciales_no_se_envia(): void
    {
        config(['ses.mode' => 'produccion']);
        Http::fake();
        $r = $this->checkedIn([$this->adult()]);

        $this->as(function () use ($r) { SendTravellerReport::dispatch($r->id); });

        $r = $this->as(fn () => $r->fresh());
        $this->assertSame('failed', $r->ses_status);
        $this->assertStringContainsString('código de establecimiento', $r->ses_error);
        $this->assertStringContainsString('credenciales', $r->ses_error);
        Http::assertNothingSent();
    }

    public function test_un_usuario_incorrecto_no_se_reintenta(): void
    {
        $this->useRealService();
        Http::fake([self::ENDPOINT => Http::response('Unauthorized', 401)]);
        $r = $this->checkedIn([$this->adult()]);

        $this->as(function () use ($r) { SendTravellerReport::dispatch($r->id); });

        $r = $this->as(fn () => $r->fresh());
        $this->assertSame('failed', $r->ses_status);
        $this->assertStringContainsString('usuario o la contraseña', $r->ses_error);
        Http::assertSentCount(1);
    }

    public function test_el_check_in_pide_parentesco_a_los_menores_y_soporte_al_dni(): void
    {
        $this->as(fn () => $this->a['reservation']->forceFill(['arrival' => today()->toDateString(), 'departure' => today()->addDays(2)->toDateString()])->save());

        $this->actingAs($this->a['user'])->post($this->url("/reservas/{$this->a['reservation']->id}/checkin"), [
            'guests' => [$this->adult(['document_support' => '']), $this->child(['kinship' => ''])],
            'signed' => true, 'payment' => 'later',
        ])->assertSessionHasErrors(['guests.0.document_support']);

        $this->actingAs($this->a['user'])->post($this->url("/reservas/{$this->a['reservation']->id}/checkin"), [
            'guests' => [$this->adult(), $this->child(['kinship' => ''])],
            'signed' => true, 'payment' => 'later',
        ])->assertSessionHasErrors(['guests.1.kinship']);

        // Completo: en modo simulado, el parte queda enviado con un código de comunicación.
        $this->actingAs($this->a['user'])->post($this->url("/reservas/{$this->a['reservation']->id}/checkin"), [
            'guests' => [$this->adult(), $this->child()],
            'signed' => true, 'payment' => 'later',
        ])->assertSessionHasNoErrors();
        $r = $this->as(fn () => $this->a['reservation']->fresh());
        $this->assertSame('sent', $r->ses_status);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $r->ses_reference);
    }

    public function test_credenciales_de_la_sociedad_cifradas_y_ocultas(): void
    {
        $entity = $this->as(fn () => $this->a['property']->legalEntity);
        $this->actingAs($this->a['user']);

        $this->put($this->url("/configuracion/sociedades/{$entity->id}/ses"), ['ses_landlord_code' => '123', 'ses_ws_user' => 'X'])
            ->assertSessionHasErrors('ses_landlord_code');
        $this->put($this->url("/configuracion/sociedades/{$entity->id}/ses"), ['ses_landlord_code' => '0000000001', 'ses_ws_user' => 'B12345678WS'])
            ->assertSessionHasErrors('ses_ws_password');
        $this->put($this->url("/configuracion/sociedades/{$entity->id}/ses"), ['ses_landlord_code' => '0000000001', 'ses_ws_user' => 'B12345678WS', 'ses_ws_password' => 'muy-secreta'])
            ->assertSessionHasNoErrors();
        // Sin contraseña nueva, se mantiene la guardada.
        $this->put($this->url("/configuracion/sociedades/{$entity->id}/ses"), ['ses_landlord_code' => '0000000002', 'ses_ws_user' => 'B12345678WS', 'ses_ws_password' => ''])
            ->assertSessionHasNoErrors();

        $this->as(function () use ($entity) {
            $e = LegalEntity::find($entity->id);
            $this->assertSame('0000000002', $e->ses_landlord_code);
            $this->assertSame('muy-secreta', $e->ses_ws_password);
            $this->assertStringNotContainsString('muy-secreta', (string) DB::table('legal_entities')->where('id', $e->id)->value('ses_ws_password'));
        });
        $this->get($this->url('/configuracion'))->assertOk()->assertDontSee('muy-secreta');

        $recepcion = $this->as(fn () => \App\Models\User::create(['name' => 'R', 'email' => 'r@a.test', 'password' => 'secret-pass', 'role' => 'recepcion', 'all_properties' => true]));
        $this->actingAs($recepcion)->put($this->url("/configuracion/sociedades/{$entity->id}/ses"), ['ses_landlord_code' => ''])->assertForbidden();
    }

    public function test_el_domicilio_y_el_contacto_quedan_cifrados(): void
    {
        $r = $this->checkedIn([$this->adult()]);

        $this->as(function () use ($r) {
            $row = DB::table('guests')->where('reservation_id', $r->id)->first();
            foreach (['address' => 'Serrano', 'phone' => '666666666', 'email' => 'juan@', 'document_support' => 'BAA123456'] as $col => $plain) {
                $this->assertStringNotContainsString($plain, (string) $row->{$col}, $col);
            }
        });
    }
}
