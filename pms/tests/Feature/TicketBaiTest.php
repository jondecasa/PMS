<?php

namespace Tests\Feature;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\TicketBaiRecord;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Invoicing\TicketBai\Certificate;
use App\Modules\Invoicing\TicketBai\Crc8;
use App\Modules\Invoicing\TicketBai\Identifier;
use App\Modules\Invoicing\TicketBai\Sender;
use App\Modules\Invoicing\TicketBai\TicketBaiChain;
use App\Modules\Invoicing\TicketBai\TicketBaiXml;
use App\Modules\Invoicing\TicketBai\Xades;
use App\Modules\Properties\Models\LegalEntity;
use App\Modules\Reservations\Actions\CreateReservation;
use App\Modules\Reservations\Models\Reservation;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** TicketBAI: fichero, firma XAdES, encadenamiento, identificador, QR, envío por territorio y configuración. */
class TicketBaiTest extends TestCase
{
    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeTenantWithData('a'); // reserva de 3 noches, 300 € en la unidad 0
    }

    private function as(callable $fn): mixed
    {
        return $this->ctx()->run($this->a['tenant'], $fn);
    }

    private function url(string $path): string
    {
        return "http://a.pms.test{$path}";
    }

    /** Sociedad de la cuenta en TicketBAI, con certificado de pruebas. */
    private function basque(string $territory = 'gipuzkoa', bool $withCertificate = true): LegalEntity
    {
        return $this->as(function () use ($territory, $withCertificate) {
            $e = LegalEntity::firstOrFail();
            $e->update(['tax_id' => 'B20000001', 'tax_system' => 'ticketbai', 'tbai_territory' => $territory]);
            if ($withCertificate) {
                ['p12' => $p12, 'password' => $pw] = Certificate::selfSigned($e->name, $e->tax_id);
                $e->update(['tbai_certificate' => base64_encode($p12), 'tbai_certificate_password' => $pw]);
            }

            return $e;
        });
    }

    private function reservation(string $from = '2027-05-03'): Reservation
    {
        return $this->as(fn () => app(CreateReservation::class)->handle([
            'unit_id' => $this->a['units'][1]->id, 'arrival' => $from,
            'departure' => date('Y-m-d', strtotime("{$from} +2 days")), 'holder_name' => 'Ane Etxeberria',
        ]));
    }

    private function invoice(Reservation $r, array $data = ['type' => 'F2'])
    {
        return $this->actingAs($this->a['user'])->post($this->url("/reservas/{$r->id}/facturar"), $data);
    }

    private static function xp(string $xml): DOMXPath
    {
        $d = new DOMDocument;
        $d->loadXML($xml);

        return new DOMXPath($d);
    }

    public function test_crc8_identificador_y_qr(): void
    {
        $this->assertSame(0xF4, Crc8::of('123456789')); // valor de comprobación de CRC-8 (polinomio 0x07)

        $id = Identifier::tbai('B20000001', Carbon::parse('2026-12-03'), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        $this->assertMatchesRegularExpression('/^TBAI-B20000001-031226-ABCDEFGHIJKLM-\d{3}$/', $id);
        $this->assertSame(Crc8::code('TBAI-B20000001-031226-ABCDEFGHIJKLM-'), substr($id, -3));
        $this->assertSame(39, strlen($id));

        $qr = Identifier::qrUrl('gipuzkoa', $id, 'S2026', '000001', '121.00');
        $this->assertStringStartsWith('https://tbai.prep.gipuzkoa.eus/qr/?id='.$id.'&s=S2026&nf=000001&i=121.00&cr=', $qr);
        [$base, $cr] = explode('&cr=', $qr);
        $this->assertSame(Crc8::code($base), $cr);

        $this->assertSame(['PAJ-S2026', '000123'], TicketBaiXml::splitNumber('PAJ-S2026-000123'));
        $this->assertSame(['', '17'], TicketBaiXml::splitNumber('17'));
    }

    public function test_la_factura_lleva_un_fichero_ticketbai_firmado_y_no_un_registro_verifactu(): void
    {
        $this->basque('gipuzkoa');
        $this->invoice($this->a['reservation'])->assertSessionHas('invoice');

        $this->as(function () {
            $inv = Invoice::with('tbaiRecords')->firstOrFail();
            $this->assertSame(0, VerifactuRecord::count());
            $rec = $inv->tbaiRecords->sole();
            $this->assertSame('alta', $rec->kind);
            $this->assertSame('gipuzkoa', $rec->territory);
            $this->assertSame('accepted', $rec->status);           // modo simulado (cola síncrona)
            $this->assertStringStartsWith('SIM', $rec->response_code);

            $xp = self::xp($rec->xml);
            $xp->registerNamespace('T', 'urn:ticketbai:emision');
            $xp->registerNamespace('ds', Xades::DS);
            $xp->registerNamespace('xades', Xades::XADES);
            $v = fn (string $q) => $xp->evaluate("string({$q})");
            $this->assertSame('1.2', $v('/T:TicketBai/Cabecera/IDVersionTBAI'));
            $this->assertSame('B20000001', $v('/T:TicketBai/Sujetos/Emisor/NIF'));
            [$serie, $num] = TicketBaiXml::splitNumber($inv->number);
            $this->assertSame($serie, $v('/T:TicketBai/Factura/CabeceraFactura/SerieFactura'));
            $this->assertSame($num, $v('/T:TicketBai/Factura/CabeceraFactura/NumFactura'));
            $this->assertSame($inv->issue_date->format('d-m-Y'), $v('/T:TicketBai/Factura/CabeceraFactura/FechaExpedicionFactura'));
            $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:\d{2}$/', $v('/T:TicketBai/Factura/CabeceraFactura/HoraExpedicionFactura'));
            $this->assertSame('S', $v('/T:TicketBai/Factura/CabeceraFactura/FacturaSimplificada'));
            $this->assertSame('300.00', $v('/T:TicketBai/Factura/DatosFactura/ImporteTotalFactura'));
            $this->assertSame('01', $v('/T:TicketBai/Factura/DatosFactura/Claves/IDClave/ClaveRegimenIvaOpTrascendencia'));
            $iva = '/T:TicketBai/Factura/TipoDesglose/DesgloseFactura/Sujeta/NoExenta/DetalleNoExenta';
            $this->assertSame('S1', $v("{$iva}/TipoNoExenta"));
            $this->assertSame('272.73', $v("{$iva}/DesgloseIVA/DetalleIVA/BaseImponible"));
            $this->assertSame('27.27', $v("{$iva}/DesgloseIVA/DetalleIVA/CuotaImpuesto"));
            $this->assertSame(0.0, $xp->evaluate('count(/T:TicketBai/HuellaTBAI/EncadenamientoFacturaAnterior)')); // primera factura
            $this->assertSame('Kaku', $v('/T:TicketBai/HuellaTBAI/Software/Nombre'));

            // Firma XAdES envuelta, con la política de Gipuzkoa, válida.
            $this->assertSame(1.0, $xp->evaluate('count(/T:TicketBai/ds:Signature)'));
            $this->assertSame('https://www.gipuzkoa.eus/ticketbai/sinadura', $v('//xades:SigPolicyId/xades:Identifier'));
            $this->assertSame([], Xades::verify($rec->xml));
            $this->assertSame($v('//ds:SignatureValue'), $rec->signature_value);

            // Identificador y QR.
            $this->assertSame(Identifier::tbai('B20000001', $inv->issue_date, $rec->signature_value), $rec->tbai_id);
            $this->assertStringContainsString('id='.rawurlencode($rec->tbai_id), $rec->qr_url);
        });
    }

    public function test_las_facturas_se_encadenan_con_la_firma_de_la_anterior_y_se_detecta_una_alteracion(): void
    {
        $entity = $this->basque('araba');
        $this->invoice($this->a['reservation']);
        $this->invoice($this->reservation(), ['type' => 'F1', 'customer_name' => 'Talleres Ugarte SL', 'customer_tax_id' => 'B95000000']);

        $this->as(function () use ($entity) {
            [$first, $second] = TicketBaiRecord::with('invoice')->orderBy('sequence')->get()->all();
            $this->assertSame($first->id, $second->previous_record_id);
            $xp = self::xp($second->xml);
            $prev = '/*/HuellaTBAI/EncadenamientoFacturaAnterior';
            [$s, $n] = TicketBaiXml::splitNumber($first->invoice->number);
            $this->assertSame($s, $xp->evaluate("string({$prev}/SerieFacturaAnterior)"));
            $this->assertSame($n, $xp->evaluate("string({$prev}/NumFacturaAnterior)"));
            $this->assertSame(substr($first->signature_value, 0, 100), $xp->evaluate("string({$prev}/SignatureValueFirmaFacturaAnterior)"));
            // Factura completa: destinatario con NIF.
            $this->assertSame('B95000000', $xp->evaluate('string(/*/Sujetos/Destinatarios/IDDestinatario/NIF)'));
            $this->assertSame('N', $xp->evaluate('string(/*/Factura/CabeceraFactura/FacturaSimplificada)'));
            $this->assertStringContainsString('https://ticketbai.araba.eus/tbai/sinadura/', $second->xml);

            $chain = app(TicketBaiChain::class);
            $this->assertSame([], $chain->verify($entity));

            // Alguien cambia el importe del primer fichero en la base de datos: la firma ya no vale.
            DB::table('ticketbai_records')->where('id', $first->id)->update(['xml' => str_replace('<ImporteTotalFactura>300.00<', '<ImporteTotalFactura>30.00<', $first->xml)]);
            $errors = $chain->verify($entity);
            $this->assertNotEmpty($errors);
            $this->assertStringContainsString('Fichero 1', $errors[0]);
        });
    }

    public function test_cliente_extranjero_desglose_por_tipo_de_operacion(): void
    {
        $this->basque('gipuzkoa');
        $this->invoice($this->a['reservation'], ['type' => 'F1', 'customer_name' => 'Hôtel Dupont SARL', 'customer_tax_id' => 'FR12345678901', 'customer_country' => 'FR']);

        $this->as(function () {
            $xp = self::xp(TicketBaiRecord::firstOrFail()->xml);
            $this->assertSame('FR', $xp->evaluate('string(/*/Sujetos/Destinatarios/IDDestinatario/IDOtro/CodigoPais)'));
            $this->assertSame('FR12345678901', $xp->evaluate('string(/*/Sujetos/Destinatarios/IDDestinatario/IDOtro/ID)'));
            $this->assertSame('272.73', $xp->evaluate('string(/*/Factura/TipoDesglose/DesgloseTipoOperacion/PrestacionServicios/Sujeta/NoExenta/DetalleNoExenta/DesgloseIVA/DetalleIVA/BaseImponible)'));
        });
    }

    public function test_rectificativa_y_anulacion(): void
    {
        $this->basque('gipuzkoa');
        $this->invoice($this->a['reservation']);
        $original = $this->as(fn () => Invoice::firstOrFail());

        $this->actingAs($this->a['user'])->post($this->url("/facturas/{$original->id}/rectificar"), ['reason' => 'Precio mal aplicado'])->assertRedirect();
        $this->as(function () use ($original) {
            $rect = Invoice::where('type', 'R5')->firstOrFail();
            $xp = self::xp($rect->tbaiAlta->xml);
            $this->assertSame('R5', $xp->evaluate('string(/*/Factura/CabeceraFactura/FacturaRectificativa/Codigo)'));
            $this->assertSame('I', $xp->evaluate('string(/*/Factura/CabeceraFactura/FacturaRectificativa/Tipo)'));
            [, $n] = TicketBaiXml::splitNumber($original->number);
            $this->assertSame($n, $xp->evaluate('string(/*/Factura/CabeceraFactura/FacturasRectificadasSustituidas/IDFacturaRectificadaSustituida/NumFactura)'));
            $this->assertSame('-300.00', $xp->evaluate('string(/*/Factura/DatosFactura/ImporteTotalFactura)'));
        });

        // Anulación de una factura emitida por error.
        $this->invoice($this->reservation());
        $wrong = $this->as(fn () => Invoice::where('type', 'F2')->where('status', 'issued')->latest('created_at')->firstOrFail());
        $this->actingAs($this->a['user'])->post($this->url("/facturas/{$wrong->id}/anular"), ['reason' => 'Emitida por error'])->assertSessionHas('success');

        $this->as(function () use ($wrong) {
            $an = TicketBaiRecord::where('kind', 'anulacion')->sole();
            $this->assertSame($wrong->id, $an->invoice_id);
            $this->assertSame('accepted', $an->status);
            $this->assertNull($an->qr_url);
            $xp = self::xp($an->xml);
            $xp->registerNamespace('T', 'urn:ticketbai:anulacion');
            $this->assertSame('B20000001', $xp->evaluate('string(/T:AnulaTicketBai/IDFactura/Emisor/NIF)'));
            [, $n] = TicketBaiXml::splitNumber($wrong->number);
            $this->assertSame($n, $xp->evaluate('string(/T:AnulaTicketBai/IDFactura/CabeceraFactura/NumFactura)'));
            $this->assertSame([], Xades::verify($an->xml));
            $this->assertSame([], app(TicketBaiChain::class)->verify(LegalEntity::firstOrFail()));
        });
    }

    public function test_sin_certificado_no_se_emite_ni_se_gasta_numero(): void
    {
        $this->basque('gipuzkoa', withCertificate: false);
        $this->invoice($this->a['reservation'])->assertSessionHas('error', fn ($m) => str_contains($m, 'no tiene certificado'));

        $this->as(function () {
            $this->assertSame(0, Invoice::count());
            $this->assertSame(0, DB::table('invoice_series')->where('next_number', '>', 1)->count());
        });
    }

    public function test_envio_a_gipuzkoa_aceptado_y_rechazado(): void
    {
        config(['ticketbai.mode' => 'pruebas']);
        $this->basque('gipuzkoa');
        $ok = '<TicketBaiResponse><Salida><IdentificadorTBAI>x</IdentificadorTBAI><Estado>00</Estado><CSV>GIP-CSV-123</CSV></Salida></TicketBaiResponse>';
        $ko = '<TicketBaiResponse><Salida><Estado>01</Estado><ResultadosValidacion><Codigo>011</Codigo><Descripcion>NIF del emisor no identificado</Descripcion></ResultadosValidacion></Salida></TicketBaiResponse>';
        Http::fakeSequence('tbai-z.prep.gipuzkoa.eus/*')->push($ok, 200)->push($ko, 200);

        $this->invoice($this->a['reservation']);
        $this->invoice($this->reservation());

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://tbai-z.prep.gipuzkoa.eus/sarrerak/alta'
            && str_starts_with($r->header('Content-Type')[0], 'application/xml')
            && str_contains($r->body(), '<T:TicketBai'));
        $this->as(function () {
            [$a, $b] = TicketBaiRecord::orderBy('sequence')->get()->all();
            $this->assertSame(['accepted', 'GIP-CSV-123'], [$a->status, $a->response_code]);
            $this->assertSame('rejected', $b->status);
            $this->assertStringContainsString('011 NIF del emisor no identificado', $b->response);
        });
    }

    public function test_envio_a_bizkaia_en_el_lroe_240(): void
    {
        config(['ticketbai.mode' => 'pruebas']);
        $this->basque('bizkaia');
        Http::fake(['pruesarrerak.bizkaia.eus/*' => Http::response('', 200, [
            'eus-bizkaia-n3-tipo-respuesta' => 'Correcto', 'eus-bizkaia-n3-identificativo' => 'BIZ-1',
        ])]);

        $this->invoice($this->a['reservation']);

        Http::assertSent(function (HttpRequest $r) {
            $data = json_decode($r->header('eus-bizkaia-n3-data')[0], true);
            $lroe = gzdecode($r->body());
            $xp = self::xp($lroe);
            $tbai = base64_decode($xp->evaluate('string(/*/FacturasEmitidas/FacturaEmitida/TicketBai)'));

            return $r->url() === 'https://pruesarrerak.bizkaia.eus/N3B4000M/aurkezpena'
                && $r->header('Content-Encoding')[0] === 'gzip'
                && $data['con'] === 'LROE' && $data['drs']['mode'] === '240' && $data['inte']['nif'] === 'B20000001'
                && $xp->evaluate('string(/*/Cabecera/Modelo)') === '240'
                && $xp->evaluate('string(/*/Cabecera/Operacion)') === 'A00'
                && str_contains($tbai, '<T:TicketBai') && Xades::verify($tbai) === [];
        });
        $this->as(fn () => $this->assertSame(['accepted', 'BIZ-1'], [TicketBaiRecord::first()->status, TicketBaiRecord::first()->response_code]));
        $this->assertTrue(Sender::isNaturalPerson('12345678Z'));
        $this->assertFalse(Sender::isNaturalPerson('B20000001'));
    }

    public function test_configuracion_sistema_fiscal_y_certificado(): void
    {
        $entity = $this->as(fn () => LegalEntity::firstOrFail());
        $this->actingAs($this->a['user']);

        $this->put($this->url("/configuracion/sociedades/{$entity->id}/fiscal"), ['tax_system' => 'ticketbai'])->assertSessionHasErrors('tbai_territory');
        $this->put($this->url("/configuracion/sociedades/{$entity->id}/fiscal"), ['tax_system' => 'ticketbai', 'tbai_territory' => 'araba'])->assertSessionHas('success');

        // Certificado: contraseña mal, luego bien.
        ['p12' => $p12, 'password' => $pw] = Certificate::selfSigned('Sociedad A SL', 'B20000001');
        $file = fn () => UploadedFile::fake()->createWithContent('firma.p12', $p12);
        $this->post($this->url("/configuracion/sociedades/{$entity->id}/certificado"), ['certificate' => $file(), 'password' => 'mal'])->assertSessionHasErrors('certificate');
        $this->post($this->url("/configuracion/sociedades/{$entity->id}/certificado"), ['certificate' => $file(), 'password' => $pw])->assertSessionHas('success');

        $this->as(function () use ($entity, $pw) {
            $e = $entity->fresh();
            $this->assertTrue($e->usesTicketBai());
            $this->assertSame($pw, $e->tbai_certificate_password);
            $this->assertNotSame($pw, DB::table('legal_entities')->where('id', $e->id)->value('tbai_certificate_password')); // cifrada
            $this->assertStringContainsString('PRUEBAS', $e->tbai_certificate_info['subject']);
        });

        // El certificado no sale hacia el navegador.
        $this->get($this->url('/configuracion'))->assertInertia(fn (Assert $p) => $p
            ->where('entities.0.tax_system', 'ticketbai')
            ->where('entities.0.tbai_territory', 'araba')
            ->missing('entities.0.tbai_certificate')
            ->missing('entities.0.tbai_certificate_password')
            ->where('tbai.mode', 'simulated'));

        // Con facturas emitidas ya no se cambia de sistema.
        $this->invoice($this->a['reservation'])->assertSessionHas('invoice');
        $this->put($this->url("/configuracion/sociedades/{$entity->id}/fiscal"), ['tax_system' => 'verifactu'])->assertSessionHasErrors('tax_system');

        // Certificado de pruebas: solo en modo simulado.
        $this->post($this->url("/configuracion/sociedades/{$entity->id}/certificado-pruebas"))->assertSessionHas('success');
        config(['ticketbai.mode' => 'pruebas']);
        $this->post($this->url("/configuracion/sociedades/{$entity->id}/certificado-pruebas"))->assertForbidden();
    }

    public function test_la_vista_de_factura_muestra_el_qr_ticketbai(): void
    {
        $this->basque('gipuzkoa');
        $this->invoice($this->a['reservation']);
        $inv = $this->as(fn () => Invoice::firstOrFail());

        $this->get($this->url("/facturas/{$inv->id}"))->assertInertia(fn (Assert $p) => $p
            ->component('InvoiceView')
            ->where('qr_url', '')
            ->where('tbai.territory', 'gipuzkoa')
            ->where('tbai.id', fn ($id) => str_starts_with($id, 'TBAI-B20000001-'))
            ->where('tbai.qr_svg', fn ($svg) => str_contains($svg, '<svg'))
            ->has('tbai.records', 1));

        $this->get($this->url('/facturas'))->assertInertia(fn (Assert $p) => $p
            ->where('invoices.0.issue_date', now()->toDateString()) // fecha tal cual, sin pasar por UTC
            ->where('chains.0.system', 'ticketbai')
            ->where('chains.0.records', 1)
            ->where('chains.0.errors', []));
    }
}
