<?php

namespace Tests\Feature;

use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use App\Modules\Ses\BookingReport;
use App\Modules\Ses\Models\SesCommunication;
use App\Modules\Ses\Municipalities;
use App\Modules\Ses\SesClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Comunicación de reservas (RH) y anulaciones a SES.Hospedajes, y el
 * buscador de municipios del INE.
 */
class SesBookingTest extends TestCase
{
    private const ENDPOINT = 'https://hospedajes.pre-ses.mir.es/hospedajes-web/ws/v1/comunicacion';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function book(array $over = []): Reservation
    {
        return $this->as(fn () => app(CreateReservation::class)->handle($over + [
            'unit_id' => $this->a['units'][1]->id,
            'arrival' => '2027-04-10',
            'departure' => '2027-04-12',
            'holder_name' => 'Ana Martín Ruiz',
            'holder_phone' => '600111222',
            'holder_email' => 'ana@example.com',
        ]));
    }

    /** @return \Illuminate\Support\Collection<int, SesCommunication> */
    private function coms(Reservation $r)
    {
        return $this->as(fn () => SesCommunication::where('reservation_id', $r->id)->orderBy('created_at')->orderBy('operation')->get());
    }

    public function test_una_reserva_directa_se_comunica_al_crearla(): void
    {
        $r = $this->book();

        $coms = $this->coms($r);
        $this->assertCount(1, $coms);
        $this->assertSame('A', $coms[0]->operation);
        $this->assertSame('RH', $coms[0]->type);
        $this->assertSame('sent', $coms[0]->status);
        $this->assertNotNull($coms[0]->reference);
    }

    public function test_sin_contacto_del_titular_queda_pendiente_y_al_completarlo_se_envia(): void
    {
        $r = $this->book(['holder_phone' => null, 'holder_email' => null]);
        $this->assertSame('failed', $this->coms($r)[0]->status);
        $this->assertStringContainsString('teléfono o email', $this->coms($r)[0]->error);

        $this->as(fn () => $r->update(['holder_phone' => '600999888']));

        $coms = $this->coms($r);
        $this->assertSame(['discarded', 'sent'], $coms->pluck('status')->all());
        $this->assertFalse($coms->contains('operation', 'B'), 'Lo que no llegó al Ministerio no se anula');
    }

    public function test_si_cambian_las_fechas_se_anula_la_anterior_y_se_comunica_de_nuevo(): void
    {
        $r = $this->book();
        $first = $this->coms($r)[0];

        $this->as(fn () => $r->update(['departure' => '2027-04-13']));

        $coms = $this->coms($r);
        $this->assertCount(3, $coms);
        $this->assertSame('cancelled', $coms->firstWhere('id', $first->id)->status);
        $annul = $coms->firstWhere('operation', 'B');
        $this->assertSame($first->id, $annul->cancels_id);
        $this->assertSame('sent', $annul->status);
        $this->assertSame('sent', $coms->where('operation', 'A')->whereNull('voided_at')->first()->status);

        // Un cambio que no se comunica (las notas) no genera nada.
        $this->as(fn () => $r->update(['notes' => 'Llega tarde']));
        $this->assertCount(3, $this->coms($r));
    }

    public function test_al_cancelar_la_reserva_se_anula_la_comunicacion(): void
    {
        $r = $this->book();
        $this->as(fn () => $r->update(['status' => Reservation::CANCELLED]));

        $coms = $this->coms($r);
        $this->assertSame(['A' => 'cancelled', 'B' => 'sent'], $coms->pluck('status', 'operation')->all());
        $this->assertNull($this->as(fn () => app(\App\Modules\Ses\BookingReports::class)->current($r->fresh())));
    }

    public function test_las_reservas_de_las_ota_solo_se_comunican_si_la_sociedad_lo_pide(): void
    {
        $r = $this->book(['channel' => 'booking']);
        $this->assertCount(0, $this->coms($r));

        $this->as(fn () => $this->a['property']->legalEntity->update(['ses_bookings' => 'all']));
        $r2 = $this->book(['channel' => 'booking', 'arrival' => '2027-05-10', 'departure' => '2027-05-12']);
        $this->assertCount(1, $this->coms($r2));

        $this->as(fn () => $this->a['property']->legalEntity->update(['ses_bookings' => 'off']));
        $r3 = $this->book(['arrival' => '2027-06-10', 'departure' => '2027-06-12']);
        $this->assertCount(0, $this->coms($r3));
    }

    public function test_xml_de_la_reserva_y_de_la_anulacion(): void
    {
        $r = $this->book();
        $this->as(fn () => $this->a['property']->update(['ses_establishment_code' => '1234567890']));
        $xml = $this->as(fn () => app(BookingReport::class)->xml($r->fresh()));

        $this->assertStringContainsString('xmlns:alt="'.BookingReport::NAMESPACE.'"', $xml);
        $this->assertStringContainsString('<establecimiento>', $xml);
        $this->assertStringContainsString('<codigo>1234567890</codigo>', $xml);
        $this->assertStringContainsString('<fechaEntrada>2027-04-10T00:00:00</fechaEntrada>', $xml);
        $this->assertStringContainsString('<rol>TI</rol>', $xml);
        $this->assertStringContainsString('<nombre>Ana</nombre>', $xml);
        $this->assertStringContainsString('<apellido1>Martín</apellido1>', $xml);
        $this->assertStringContainsString('<apellido2>Ruiz</apellido2>', $xml);
        $this->assertStringContainsString('<telefono>600111222</telefono>', $xml);

        $cancel = BookingReport::cancelXml(['44444444-4444-4444-4444-444444444441']);
        $this->assertStringContainsString('<anul:comunicaciones xmlns:anul="http://www.neg.hospedajes.mir.es/anularComunicacion">', $cancel);
        $this->assertStringContainsString('<anul:codigoComunicacion>44444444-4444-4444-4444-444444444441</anul:codigoComunicacion>', $cancel);
    }

    public function test_con_el_servicio_real_envia_rh_y_la_anulacion_con_la_operacion_b(): void
    {
        config(['ses.mode' => 'pruebas']);
        $this->as(function () {
            $this->a['property']->update(['ses_establishment_code' => '1234567890']);
            $this->a['property']->legalEntity->update(['ses_landlord_code' => '0000000001', 'ses_ws_user' => 'B12345678WS', 'ses_ws_password' => 'secreta']);
        });
        $ok = self::soap('<respuesta><codigoRetorno>0</codigoRetorno><descripcion>Ok</descripcion><lote>11111111-1111-1111-1111-111111111111</lote></respuesta>');
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push($ok)
            ->push(self::lotResponse('<codigoComunicacion>22222222-2222-2222-2222-222222222222</codigoComunicacion>'))
            ->push($ok)
            ->push(self::lotResponse('')),
        ]);

        $r = $this->book();
        $this->assertSame('22222222-2222-2222-2222-222222222222', $this->coms($r)[0]->reference);
        $this->as(fn () => $r->update(['status' => Reservation::CANCELLED]));

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->body())->values();
        $this->assertCount(4, $sent);
        $this->assertStringContainsString('<tipoOperacion>A</tipoOperacion><tipoComunicacion>RH</tipoComunicacion>', $sent[0]);
        preg_match('#<solicitud>(.+)</solicitud>#', $sent[0], $m);
        $this->assertStringContainsString('<rol>TI</rol>', SesClient::unpack($m[1]));
        $this->assertStringContainsString('<tipoOperacion>B</tipoOperacion>', $sent[2]);
        $this->assertStringNotContainsString('<tipoComunicacion>', $sent[2]);
        preg_match('#<solicitud>(.+)</solicitud>#', $sent[2], $m);
        $this->assertStringContainsString('22222222-2222-2222-2222-222222222222', SesClient::unpack($m[1]));
        $this->assertSame(['A' => 'cancelled', 'B' => 'sent'], $this->coms($r)->pluck('status', 'operation')->all());
    }

    public function test_reintentar_una_comunicacion_fallida_desde_la_ficha(): void
    {
        $r = $this->book();
        $c = $this->coms($r)[0];
        $this->as(fn () => $c->forceFill(['status' => 'failed', 'error' => 'Caído', 'reference' => null])->save());

        $this->actingAs($this->a['user'])->post("http://a.pms.test/reservations/{$r->id}/ses-booking/{$c->id}")->assertSessionHas('success');
        $this->assertSame('sent', $this->as(fn () => $c->fresh())->status);

        $show = $this->actingAs($this->a['user'])->getJson("http://a.pms.test/reservations/{$r->id}")->assertOk();
        $this->assertSame('sent', $show->json('ses_bookings.0.status'));
    }

    public function test_municipios_del_ine(): void
    {
        $this->assertTrue(Municipalities::exists('28079'));
        $this->assertFalse(Municipalities::exists('99999'));
        $this->assertSame('Madrid (Madrid)', Municipalities::label('28079'));
        $this->assertSame('A Coruña (A Coruña)', Municipalities::label('15030'));
        $this->assertFileExists(public_path('data/ine-municipios.json'));

        $errors = \App\Modules\Reservations\Actions\FrontDesk::guestErrors([
            ['country' => 'ES', 'municipality_code' => '99999', 'birth_date' => '1980-01-01', 'document_number' => 'X'],
            ['country' => 'ES', 'municipality_code' => '28079', 'birth_date' => '1980-01-01', 'document_number' => 'X'],
        ], '2027-04-10');
        $this->assertArrayHasKey('guests.0.municipality_code', $errors);
        $this->assertArrayNotHasKey('guests.1.municipality_code', $errors);
    }

    private static function soap(string $body): string
    {
        return '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Header/><SOAP-ENV:Body>'
            .'<ns3:comunicacionResponse xmlns:ns3="http://www.soap.servicios.hospedajes.mir.es/comunicacion">'.$body
            .'</ns3:comunicacionResponse></SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    private static function lotResponse(string $result): string
    {
        return self::soap('<respuesta><codigo>0</codigo><descripcion>Ok</descripcion></respuesta><resultado>'
            .'<lote>11111111-1111-1111-1111-111111111111</lote><codigoEstado>1</codigoEstado><descEstado>Ok</descEstado>'
            ."<resultadoComunicaciones><resultadoComunicacion><orden>1</orden>{$result}</resultadoComunicacion></resultadoComunicaciones>"
            .'</resultado>');
    }
}
