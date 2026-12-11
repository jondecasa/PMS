<?php

namespace App\Modules\Ses;

use App\Modules\Properties\Models\LegalEntity;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Cliente del "Servicio de Comunicación" de SES.Hospedajes (SOAP, operación
 * comunicacion). La solicitud viaja como XML en UTF-8, comprimido en ZIP y
 * codificado en Base64, con autenticación HTTP básica del arrendador.
 *
 * En modo "simulated" no se conecta: devuelve un lote y, al consultarlo, un
 * código de comunicación por cada parte, como haría el Ministerio.
 */
class SesClient
{
    public const SOAP_NS = 'http://www.soap.servicios.hospedajes.mir.es/comunicacion';
    public const QUERY_NS = 'http://www.neg.hospedajes.mir.es/consultarComunicacion';

    /** Estados de un lote (codigoEstado). */
    public const LOT_OK = 1;
    public const LOT_HEADER_ERROR = 2;
    public const LOT_UNEXPECTED = 3;
    public const LOT_PROCESSING = 4;
    public const LOT_PENDING = 5;
    public const LOT_PARTIAL = 6;

    public static function mode(): string
    {
        return (string) config('ses.mode', 'simulated');
    }

    public static function simulated(): bool
    {
        return self::mode() === 'simulated';
    }

    /**
     * Alta de comunicaciones (operación A).
     *
     * @return array{code: int, description: string, lot: ?string}
     */
    public function submit(LegalEntity $entity, string $type, string $xml): array
    {
        if (self::simulated()) {
            return ['code' => 0, 'description' => 'Ok', 'lot' => (string) Str::uuid()];
        }

        $doc = $this->call($entity, 'A', $type, $xml);

        return [
            'code' => (int) $this->value($doc, 'codigoRetorno', $this->value($doc, 'codigo', '10999')),
            'description' => (string) $this->value($doc, 'descripcion', ''),
            'lot' => $this->value($doc, 'lote'),
        ];
    }

    /**
     * Anula comunicaciones ya aceptadas (operación B). El Ministerio devuelve
     * un lote, que se consulta como el de un alta.
     *
     * @param  array<int, string>  $codes  códigos de comunicación
     * @return array{code: int, description: string, lot: ?string}
     */
    public function annul(LegalEntity $entity, array $codes): array
    {
        if (self::simulated()) {
            return ['code' => 0, 'description' => 'Ok', 'lot' => (string) Str::uuid()];
        }

        $doc = $this->call($entity, 'B', null, BookingReport::cancelXml($codes));

        return [
            'code' => (int) $this->value($doc, 'codigoRetorno', $this->value($doc, 'codigo', '10999')),
            'description' => (string) $this->value($doc, 'descripcion', ''),
            'lot' => $this->value($doc, 'lote'),
        ];
    }

    /**
     * Resultado de un lote (operación C). Con estado 1 o 6, el resultado de
     * cada comunicación en el orden en que se enviaron.
     *
     * @return array{code: int, description: string, state: ?int, state_text: ?string, results: array<int, array{order: int, code: ?string, error: ?string}>}
     */
    public function lot(LegalEntity $entity, string $lot, int $expected = 1): array
    {
        if (self::simulated()) {
            return [
                'code' => 0, 'description' => 'Ok', 'state' => self::LOT_OK, 'state_text' => 'Lote tramitado sin errores',
                'results' => array_map(fn ($i) => ['order' => $i, 'code' => (string) Str::uuid(), 'error' => null], range(1, $expected)),
            ];
        }

        $query = new DOMDocument('1.0', 'UTF-8');
        $root = $query->createElementNS(self::QUERY_NS, 'con:lotes');
        $root->appendChild($query->createElementNS(self::QUERY_NS, 'con:lote', $lot));
        $query->appendChild($root);
        $doc = $this->call($entity, 'C', null, $query->saveXML());

        $xp = new DOMXPath($doc);
        $results = [];
        // La especificación escribe a veces "resutadoComunicacion": se aceptan las dos.
        foreach ($xp->query('//*[local-name()="resultadoComunicacion" or local-name()="resutadoComunicacion"]') as $node) {
            $get = fn (string $n) => ($x = $xp->query('./*[local-name()="'.$n.'"]', $node)->item(0)) ? trim($x->textContent) : null;
            $results[] = [
                'order' => (int) $get('orden'),
                'code' => $get('codigoComunicacion'),
                'error' => $get('error') ? trim(($get('tipoError') ? $get('tipoError').': ' : '').$get('error')) : null,
            ];
        }
        $state = $this->value($doc, 'codigoEstado');

        return [
            'code' => (int) $this->value($doc, 'codigo', $this->value($doc, 'codigoRetorno', '10999')),
            'description' => (string) $this->value($doc, 'descripcion', ''),
            'state' => $state === null ? null : (int) $state,
            'state_text' => $this->value($doc, 'descEstado'),
            'results' => $results,
        ];
    }

    /**
     * Tabla maestra del Ministerio (operación catalogo): SEXO, TIPO_DOCUMENTO,
     * TIPO_PAGO, TIPO_PARENTESCO... Sin nombre, la lista de tablas.
     *
     * @return array<string, string>  código => descripción
     */
    public function catalog(LegalEntity $entity, ?string $table = null): array
    {
        if (self::simulated()) {
            throw new SesException(__('El catálogo solo se puede consultar en modo pruebas o producción.'), permanent: true);
        }
        $e = fn (string $v) => htmlspecialchars($v, ENT_XML1);
        $body = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:com="'.self::SOAP_NS.'">'
            .'<soapenv:Header/><soapenv:Body><com:catalogoRequest><peticion>'
            .($table ? '<catalogo>'.$e($table).'</catalogo>' : '')
            .'</peticion></com:catalogoRequest></soapenv:Body></soapenv:Envelope>';
        $doc = $this->post($entity, $body);

        $xp = new DOMXPath($doc);
        $out = [];
        foreach ($xp->query('//*[local-name()="tupla"]') as $node) {
            $code = $xp->query('./*[local-name()="codigo"]', $node)->item(0)?->textContent;
            $out[trim((string) $code)] = trim((string) $xp->query('./*[local-name()="descripcion"]', $node)->item(0)?->textContent);
        }

        return $out;
    }

    /** Solicitud: XML -> ZIP -> Base64. */
    public static function pack(string $xml): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ses');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('solicitud.xml', $xml);
        $zip->close();
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);

        return base64_encode($data);
    }

    /** Inverso de pack(), para pruebas y diagnóstico. */
    public static function unpack(string $base64): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ses');
        file_put_contents($tmp, base64_decode($base64, true) ?: '');
        $zip = new ZipArchive;
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Solicitud SES no válida');
        }
        $xml = (string) $zip->getFromIndex(0);
        $zip->close();
        @unlink($tmp);

        return $xml;
    }

    public static function envelope(string $landlord, string $operation, ?string $type, string $xml): string
    {
        $e = fn (string $v) => htmlspecialchars($v, ENT_XML1);
        $typeTag = $type ? "<tipoComunicacion>{$e($type)}</tipoComunicacion>" : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:com="'.self::SOAP_NS.'">'
            .'<soapenv:Header/><soapenv:Body><com:comunicacionRequest><peticion><cabecera>'
            ."<codigoArrendador>{$e($landlord)}</codigoArrendador>"
            .'<aplicacion>'.$e(mb_substr((string) config('ses.application'), 0, 50)).'</aplicacion>'
            ."<tipoOperacion>{$e($operation)}</tipoOperacion>{$typeTag}"
            .'</cabecera><solicitud>'.self::pack($xml).'</solicitud></peticion></com:comunicacionRequest>'
            .'</soapenv:Body></soapenv:Envelope>';
    }

    private function call(LegalEntity $entity, string $operation, ?string $type, string $xml): DOMDocument
    {
        return $this->post($entity, self::envelope((string) $entity->ses_landlord_code, $operation, $type, $xml));
    }

    private function post(LegalEntity $entity, string $body): DOMDocument
    {
        if (! $entity->ses_landlord_code || ! $entity->ses_ws_user || ! $entity->ses_ws_password) {
            throw new SesException(__('La sociedad no tiene las credenciales del servicio web de SES.Hospedajes.'));
        }
        $url = config('ses.endpoints.'.self::mode()) ?? throw new SesException('Modo SES no válido: '.self::mode());

        $request = Http::withBasicAuth($entity->ses_ws_user, $entity->ses_ws_password)
            ->withHeaders(['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => '""'])
            ->timeout((int) config('ses.timeout', 30));
        if ($ca = config('ses.ca_bundle')) {
            $request = $request->withOptions(['verify' => $ca]);
        }

        try {
            $response = $request->withBody($body, 'text/xml; charset=utf-8')->post($url);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new SesException(__('No se puede conectar con SES.Hospedajes: :error', ['error' => $e->getMessage()]));
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new SesException(__('SES.Hospedajes rechaza el usuario o la contraseña del servicio web.'), permanent: true);
        }

        $doc = new DOMDocument;
        if (! $response->body() || ! @$doc->loadXML($response->body())) {
            throw new SesException(__('SES.Hospedajes no responde correctamente (HTTP :status).', ['status' => $response->status()]));
        }

        return $doc;
    }

    private function value(DOMDocument $doc, string $name, ?string $default = null): ?string
    {
        $node = (new DOMXPath($doc))->query('//*[local-name()="'.$name.'"]')->item(0);

        return $node ? trim($node->textContent) : $default;
    }
}
