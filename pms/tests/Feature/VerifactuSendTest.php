<?php

namespace Tests\Feature;

use App\Modules\Invoicing\Invoicing;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\TicketBai\Certificate;
use App\Modules\Invoicing\Verifactu\Envelope;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Envío real a la AEAT (VERI*FACTU): esquema oficial, respuestas, control de flujo y errores. */
class VerifactuSendTest extends TestCase
{
    private const URL = 'https://prewww1.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a');
        // NIF de 9 caracteres, como exige el esquema de la AEAT.
        $this->as(fn () => $this->a['property']->legalEntity()->first()->update(['tax_id' => 'B12345674']));
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function reservation(int $unit = 1, string $from = '2027-05-03'): Reservation
    {
        return $this->as(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][$unit]->id, 'arrival' => $from,
            'departure' => date('Y-m-d', strtotime("{$from} +2 days")), 'holder_name' => 'Lucía Martín',
        ]));
    }

    /** Modo de pruebas de la AEAT, con datos de fabricante y certificado en la sociedad. */
    private function real(): void
    {
        config(['verifactu.mode' => 'aeat_test', 'verifactu.software.producer_name' => 'Kaku Software SL', 'verifactu.software.producer_tax_id' => 'B99999999']);
        $this->as(function () {
            $entity = $this->entity();
            ['p12' => $p12, 'password' => $pass] = Certificate::selfSigned($entity->name, $entity->tax_id);
            $entity->update(['tbai_certificate' => base64_encode($p12), 'tbai_certificate_password' => $pass]);
        });
    }

    /** Respuesta de la AEAT con una línea por factura: [número, estado, código, descripción, duplicado]. */
    private static function response(array $lines, int $wait = 60, string $state = 'Correcto'): string
    {
        $xml = '';
        foreach ($lines as [$number, $estado, $code, $desc, $dup, $op]) {
            $xml .= '<tikR:RespuestaLinea><tikR:IDFactura><tik:IDEmisorFactura>B12345678</tik:IDEmisorFactura><tik:NumSerieFactura>'.$number.'</tik:NumSerieFactura><tik:FechaExpedicionFactura>01-01-2027</tik:FechaExpedicionFactura></tikR:IDFactura>'
                .'<tikR:Operacion><tik:TipoOperacion>'.($op ?? 'Alta').'</tik:TipoOperacion></tikR:Operacion><tikR:EstadoRegistro>'.$estado.'</tikR:EstadoRegistro>'
                .($code ? '<tikR:CodigoErrorRegistro>'.$code.'</tikR:CodigoErrorRegistro><tikR:DescripcionErrorRegistro>'.$desc.'</tikR:DescripcionErrorRegistro>' : '')
                .($dup ? '<tikR:RegistroDuplicado><tik:IdPeticionRegistroDuplicado>1</tik:IdPeticionRegistroDuplicado><tik:EstadoRegistroDuplicado>'.$dup.'</tik:EstadoRegistroDuplicado></tikR:RegistroDuplicado>' : '')
                .'</tikR:RespuestaLinea>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Header/><env:Body Id="Body">'
            .'<tikR:RespuestaRegFactuSistemaFacturacion xmlns:tikR="https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/RespuestaSuministro.xsd" xmlns:tik="https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroInformacion.xsd">'
            .'<tikR:CSV>A-YDSW8NLFLANWPM</tikR:CSV><tikR:DatosPresentacion><tik:NIFPresentador>B12345678</tik:NIFPresentador><tik:TimestampPresentacion>2027-01-01T10:00:00+01:00</tik:TimestampPresentacion></tikR:DatosPresentacion>'
            .'<tikR:Cabecera><tik:ObligadoEmision><tik:NombreRazon>X</tik:NombreRazon><tik:NIF>B12345678</tik:NIF></tik:ObligadoEmision></tikR:Cabecera>'
            .'<tikR:TiempoEsperaEnvio>'.$wait.'</tikR:TiempoEsperaEnvio><tikR:EstadoEnvio>'.$state.'</tikR:EstadoEnvio>'.$xml
            .'</tikR:RespuestaRegFactuSistemaFacturacion></env:Body></env:Envelope>';
    }

    private function entity(): \App\Modules\Properties\Models\LegalEntity
    {
        return $this->as(fn () => $this->a['property']->legalEntity()->first());
    }

    public function test_las_peticiones_cumplen_el_esquema_oficial_de_la_aeat(): void
    {
        $inv = app(Invoicing::class);
        $this->as(function () use ($inv) {
            $simple = $inv->issueForReservation($this->a['reservation'], 'F2', [], null);
            $inv->issueForReservation($this->reservation(), 'F1', ['name' => 'Empresa SL', 'tax_id' => 'B12345678'], null);
            $inv->issueForReservation($this->reservation(1, '2027-07-01'), 'F1', ['name' => 'Société SARL', 'tax_id' => 'FR12345678901', 'country' => 'FR'], null);
            $inv->rectify($simple->fresh(), 'Error en el importe', null);
            $other = $inv->issueForReservation($this->reservation(1, '2027-06-10'), 'F2', [], null);
            $inv->void($other->fresh(), 'Emitida por error');

            $records = VerifactuRecord::with('invoice')->orderBy('sequence')->get();
            $this->assertGreaterThanOrEqual(6, $records->count());
            $this->assertSame([], Envelope::validate(Envelope::body($this->entity(), $records)));
        });
    }

    public function test_envia_con_certificado_y_guarda_el_csv(): void
    {
        $this->real();
        Http::fake(fn (Request $r) => Http::response(self::response([[Invoice::latest('created_at')->value('number'), 'Correcto', null, null, null, null]])));

        $invoice = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));

        Http::assertSent(fn (Request $r) => $r->url() === self::URL
            && str_contains($r->body(), '<sum:RegFactuSistemaFacturacion')
            && str_contains($r->body(), '<sum1:NIF>'.$this->entity()->tax_id.'</sum1:NIF>')
            && str_contains($r->body(), $invoice->number)
            && $r->hasHeader('SOAPAction'));
        $this->as(function () use ($invoice) {
            $rec = $invoice->altaRecord()->first();
            $this->assertSame('accepted', $rec->status);
            $this->assertSame('A-YDSW8NLFLANWPM', $rec->aeat_csv);
            $this->assertSame(1, $rec->attempts);
        });
    }

    public function test_control_de_flujo_espera_el_tiempo_que_marca_la_aeat(): void
    {
        $this->real();
        Http::fake(fn () => Http::response(self::response(
            Invoice::pluck('number')->map(fn ($n) => [$n, 'Correcto', null, null, null, null])->all(), 120)));
        $inv = app(Invoicing::class);

        $first = $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));
        $second = $this->as(fn () => $inv->issueForReservation($this->reservation(), 'F2', [], null));
        Http::assertSentCount(1); // el segundo espera los 120 s
        $this->as(fn () => $this->assertSame('pending', $second->altaRecord()->first()->status));

        $this->travel(121)->seconds();
        $this->artisan('verifactu:send')->assertSuccessful();
        Http::assertSentCount(2);
        $this->as(fn () => $this->assertSame('accepted', $second->altaRecord()->first()->status));
    }

    public function test_rechazos_avisos_y_duplicados(): void
    {
        $this->real();
        $inv = app(Invoicing::class);
        // La AEAT responde a cada factura de la petición con el estado que toque en cada paso.
        $reply = [];
        $sent = [];
        Http::fake(function (Request $r) use (&$reply, &$sent) {
            preg_match_all('#<sum1:IDFactura>.*?<sum1:NumSerieFactura>([^<]+)<#s', $r->body(), $m); // no el del registro anterior
            $numbers = array_values(array_unique($m[1]));
            $sent[] = $numbers;

            return Http::response(self::response(array_map(fn ($n) => [$n, ...$reply], $numbers)));
        });

        $reply = ['Incorrecto', '1100', 'Valor o tipo incorrecto del campo: NIF', null, null];
        $bad = $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->as(function () use ($bad) {
            $rec = $bad->altaRecord()->first();
            $this->assertSame('rejected', $rec->status);
            $this->assertStringContainsString('[1100] Valor o tipo incorrecto', $rec->aeat_response);
        });

        // Un rechazado no se reenvía tal cual: la AEAT lo volvería a rechazar.
        $this->travel(61)->seconds();
        $reply = ['AceptadoConErrores', '2000', 'Aviso de prueba', null, null];
        $warn = $this->as(fn () => $inv->issueForReservation($this->reservation(), 'F2', [], null));
        $this->assertSame([[$bad->number], [$warn->number]], $sent);
        $this->as(function () use ($warn) {
            $rec = $warn->altaRecord()->first();
            $this->assertSame('accepted', $rec->status);
            $this->assertStringContainsString('Aceptado con errores: [2000] Aviso de prueba', $rec->aeat_response);
        });

        // Duplicado de un registro que la AEAT ya tenía aceptado: queda aceptado.
        $this->travel(61)->seconds();
        $reply = ['Incorrecto', '3000', 'Registro de facturación duplicado.', 'Correcta', null];
        $dup = $this->as(fn () => $inv->issueForReservation($this->reservation(1, '2027-07-01'), 'F2', [], null));
        $this->as(fn () => $this->assertSame('accepted', $dup->altaRecord()->first()->status));
    }

    public function test_un_fault_deja_los_registros_pendientes_con_el_motivo(): void
    {
        $this->real();
        Http::fake([self::URL => Http::response('<?xml version="1.0" encoding="UTF-8"?><env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Body><env:Fault><faultcode>env:Client</faultcode><faultstring>Codigo[4104].El NIF del titular en la cabecera no está identificado.</faultstring></env:Fault></env:Body></env:Envelope>', 500)]);

        $invoice = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));

        $this->as(function () use ($invoice) {
            $rec = $invoice->altaRecord()->first();
            $this->assertSame('pending', $rec->status);
            $this->assertStringContainsString('Codigo[4104]', $rec->aeat_response);
        });
    }

    public function test_sin_datos_del_fabricante_o_sin_certificado_no_se_envia_nada(): void
    {
        $this->real();
        config(['verifactu.software.producer_tax_id' => 'B00000000']);
        Http::fake();
        $invoice = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        Http::assertNothingSent();
        $this->as(fn () => $this->assertStringContainsString('VERIFACTU_PRODUCER_NIF', $invoice->altaRecord()->first()->aeat_response));

        config(['verifactu.software.producer_tax_id' => 'B99999999']);
        $this->as(fn () => $this->entity()->update(['tbai_certificate' => null, 'tbai_certificate_password' => null]));
        $this->travel(16)->minutes();
        $this->artisan('verifactu:send')->assertSuccessful();
        Http::assertNothingSent();
        $this->as(fn () => $this->assertStringContainsString('no tiene certificado electrónico', $invoice->altaRecord()->first()->aeat_response));
    }

    /**
     * AEAT falsa: responde a cada registro de la petición con lo que haya en
     * $reply en ese momento ([estado, código, descripción, duplicado]).
     */
    private function fakeAeat(array &$reply): void
    {
        Http::fake(function (Request $r) use (&$reply) {
            preg_match_all('#<sum1:Registro(Alta|Anulacion)>.*?<sum1:NumSerieFactura(?:Anulada)?>([^<]+)<#s', $r->body(), $m, PREG_SET_ORDER);
            $lines = array_map(fn ($x) => [$x[2], ...$reply, $x[1] === 'Anulacion' ? 'Anulacion' : 'Alta'], $m);

            return Http::response(self::response($lines));
        });
    }

    public function test_un_alta_rechazada_se_corrige_con_un_registro_nuevo(): void
    {
        $this->real();
        $reply = ['Incorrecto', '4109', 'El NIF no está identificado. NIF:B12345674. NOMBRE_RAZON:Sociedad a SL', null];
        $this->fakeAeat($reply);
        $invoice = $this->as(fn () => app(Invoicing::class)->issueForReservation($this->a['reservation'], 'F2', [], null));
        $rejected = $this->as(fn () => $invoice->altaRecord()->first());
        $this->assertSame('rejected', $rejected->status);

        // Se corrige la razón social y se reenvía desde la factura.
        $this->as(fn () => $this->entity()->update(['name' => 'Sociedad A Correcta SL']));
        $reply = ['Correcto', null, null, null];
        $this->travel(61)->seconds();
        $this->actingAs($this->a['user'])->post("http://a.pms.test/invoices/{$invoice->id}/resubmit")->assertSessionHas('success');

        $this->as(function () use ($invoice, $rejected) {
            $new = $invoice->altaRecord()->first();
            $this->assertNotSame($rejected->id, $new->id);
            $this->assertSame($rejected->id, $new->corrects_record_id);
            $this->assertSame('Subsanacion=S;RechazoPrevio=X', $new->flags);
            $this->assertStringContainsString('<sum1:Subsanacion>S</sum1:Subsanacion>', $new->xml);
            $this->assertStringContainsString('<sum1:RechazoPrevio>X</sum1:RechazoPrevio>', $new->xml);
            $this->assertStringContainsString('Sociedad A Correcta SL', $new->xml);
            $this->assertSame($rejected->hash, $new->previous_hash); // encadenado al rechazado, que era el último
            $this->assertSame('accepted', $new->status);
            $this->assertSame('rejected', $rejected->fresh()->status); // el rechazado no se toca
            $this->assertSame([], app(\App\Modules\Invoicing\Verifactu\Chain::class)->verify($this->entity()));
            $this->assertSame([], Envelope::validate(Envelope::body($this->entity(), VerifactuRecord::with('invoice')->orderBy('sequence')->get())));
        });

        // Ya no hay nada rechazado que corregir.
        $this->actingAs($this->a['user'])->post("http://a.pms.test/invoices/{$invoice->id}/resubmit")->assertSessionHas('error');
    }

    public function test_correccion_de_anulaciones_rechazadas(): void
    {
        $this->real();
        $inv = app(Invoicing::class);
        $reply = ['Correcto', null, null, null];
        $this->fakeAeat($reply);

        // Alta aceptada y anulación rechazada → RechazoPrevio=S.
        $a = $this->as(fn () => $inv->issueForReservation($this->a['reservation'], 'F2', [], null));
        $this->travel(61)->seconds();
        $reply = ['Incorrecto', '1100', 'Valor incorrecto', null];
        $this->as(fn () => $inv->void($a->fresh(), 'Emitida por error'));
        $this->travel(61)->seconds();
        $reply = ['Correcto', null, null, null];
        $fix = $this->as(fn () => $inv->correctRejected($a));
        $this->assertSame(['anulacion', 'RechazoPrevio=S', 'accepted'], [$fix->kind, $fix->flags, $this->as(fn () => $fix->fresh()->status)]);
        $this->assertStringContainsString('<sum1:RechazoPrevio>S</sum1:RechazoPrevio>', $fix->xml);

        // Alta rechazada, anulada sin corregir, y la anulación también rechazada → SinRegistroPrevio=S.
        $this->travel(61)->seconds();
        $reply = ['Incorrecto', '1100', 'Valor incorrecto', null];
        $b = $this->as(fn () => $inv->issueForReservation($this->reservation(), 'F2', [], null));
        $this->travel(61)->seconds();
        $this->as(fn () => $inv->void($b->fresh(), 'Emitida por error'));
        $this->travel(61)->seconds();
        $reply = ['Correcto', null, null, null];
        $fix = $this->as(fn () => $inv->correctRejected($b));
        $this->assertSame(['anulacion', 'SinRegistroPrevio=S', 'accepted'], [$fix->kind, $fix->flags, $this->as(fn () => $fix->fresh()->status)]);

        $this->as(fn () => $this->assertSame([], Envelope::validate(Envelope::body($this->entity(), VerifactuRecord::with('invoice')->orderBy('sequence')->get()))));
    }

    public function test_respuesta_de_la_aeat_se_lee_entera(): void
    {
        $r = Envelope::parse(self::response([['F1', 'Incorrecto', '3000', 'Duplicado', 'Anulada', 'Anulacion']], 30, 'Incorrecto'));
        $this->assertNull($r['fault']);
        $this->assertSame(30, $r['wait']);
        $this->assertSame('Incorrecto', $r['state']);
        $this->assertSame(['number' => 'F1', 'kind' => 'anulacion', 'state' => 'Incorrecto', 'code' => '3000', 'message' => 'Duplicado', 'duplicate' => 'Anulada'], $r['lines'][0]);
    }
}
