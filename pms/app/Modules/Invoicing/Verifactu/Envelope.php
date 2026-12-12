<?php

namespace App\Modules\Invoicing\Verifactu;

use App\Modules\Invoicing\InvoicingError;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Properties\Models\LegalEntity;
use DOMDocument;
use DOMXPath;

/**
 * Petición SOAP de remisión voluntaria VERI*FACTU (RegFactuSistemaFacturacion,
 * SuministroLR.xsd) y lectura de su respuesta (RespuestaRegFactuSistemaFacturacion,
 * RespuestaSuministro.xsd). Los registros van tal como se guardaron al generarse.
 */
class Envelope
{
    public const SOAP_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    public const LR_NS = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroLR.xsd';

    /** Esquemas oficiales (copia local en resources/xsd/verifactu). */
    public static function schema(string $file = 'SuministroLR.xsd'): string
    {
        return resource_path('xsd/verifactu/'.$file);
    }

    /** @param  iterable<VerifactuRecord>  $records */
    public static function request(LegalEntity $entity, iterable $records): string
    {
        return self::wrap(self::body($entity, $records));
    }

    /**
     * Solo el cuerpo (RegFactuSistemaFacturacion), que es lo que valida el XSD.
     *
     * @param  iterable<VerifactuRecord>  $records
     */
    public static function body(LegalEntity $entity, iterable $records): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->createElementNS(self::LR_NS, 'sum:RegFactuSistemaFacturacion');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:sum1', RecordXml::NS);
        $doc->appendChild($root);

        $head = $root->appendChild($doc->createElementNS(self::LR_NS, 'sum:Cabecera'));
        $obligado = $head->appendChild($doc->createElementNS(RecordXml::NS, 'sum1:ObligadoEmision'));
        $obligado->appendChild($doc->createElementNS(RecordXml::NS, 'sum1:NombreRazon'))->appendChild($doc->createTextNode(mb_substr($entity->name, 0, 120)));
        $obligado->appendChild($doc->createElementNS(RecordXml::NS, 'sum1:NIF'))->appendChild($doc->createTextNode((string) $entity->tax_id));

        foreach ($records as $record) {
            $fragment = new DOMDocument;
            if (! @$fragment->loadXML($record->xml)) {
                throw new InvoicingError(__('El registro #:n de :name no es un XML válido.', ['n' => $record->sequence, 'name' => $entity->name]));
            }
            $root->appendChild($doc->createElementNS(self::LR_NS, 'sum:RegistroFactura'))
                ->appendChild($doc->importNode($fragment->documentElement, true));
        }

        return $doc;
    }

    /** Errores de validación contra el XSD oficial (vacío si es válido). */
    public static function validate(DOMDocument $body): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $ok = $body->schemaValidate(self::schema());
        $errors = $ok ? [] : array_map(fn ($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_values(array_unique($errors));
    }

    private static function wrap(DOMDocument $body): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $env = $doc->appendChild($doc->createElementNS(self::SOAP_NS, 'soapenv:Envelope'));
        $env->appendChild($doc->createElementNS(self::SOAP_NS, 'soapenv:Header'));
        $env->appendChild($doc->createElementNS(self::SOAP_NS, 'soapenv:Body'))
            ->appendChild($doc->importNode($body->documentElement, true));

        return $doc->saveXML();
    }

    /**
     * Respuesta de la AEAT.
     *
     * @return array{fault: ?string, csv: ?string, wait: ?int, state: ?string, lines: array<int, array{number: string, kind: string, state: string, code: ?string, message: ?string, duplicate: ?string}>}
     */
    public static function parse(string $xml): array
    {
        $doc = new DOMDocument;
        if ($xml === '' || ! @$doc->loadXML($xml)) {
            return ['fault' => __('Respuesta no válida de la AEAT.'), 'csv' => null, 'wait' => null, 'state' => null, 'lines' => []];
        }
        $xp = new DOMXPath($doc);
        $text = fn (string $path, $ctx = null) => trim((string) $xp->evaluate("string({$path})", $ctx)) ?: null;

        if ($fault = $xp->query('//*[local-name()="Fault"]')->item(0)) {
            return ['fault' => $text('*[local-name()="faultstring"]', $fault) ?? __('Error de la AEAT.'), 'csv' => null, 'wait' => null, 'state' => null, 'lines' => []];
        }
        $resp = $xp->query('//*[local-name()="RespuestaRegFactuSistemaFacturacion"]')->item(0);
        if (! $resp) {
            return ['fault' => __('Respuesta no válida de la AEAT.'), 'csv' => null, 'wait' => null, 'state' => null, 'lines' => []];
        }

        $lines = [];
        foreach ($xp->query('*[local-name()="RespuestaLinea"]', $resp) as $l) {
            $lines[] = [
                'number' => (string) $text('*[local-name()="IDFactura"]/*[local-name()="NumSerieFactura"]', $l),
                'kind' => $text('*[local-name()="Operacion"]/*[local-name()="TipoOperacion"]', $l) === 'Anulacion' ? 'anulacion' : 'alta',
                'state' => (string) $text('*[local-name()="EstadoRegistro"]', $l),
                'code' => $text('*[local-name()="CodigoErrorRegistro"]', $l),
                'message' => $text('*[local-name()="DescripcionErrorRegistro"]', $l),
                'duplicate' => $text('*[local-name()="RegistroDuplicado"]/*[local-name()="EstadoRegistroDuplicado"]', $l),
            ];
        }
        $wait = $text('*[local-name()="TiempoEsperaEnvio"]', $resp);

        return [
            'fault' => null,
            'csv' => $text('*[local-name()="CSV"]', $resp),
            'wait' => $wait !== null ? (int) $wait : null,
            'state' => $text('*[local-name()="EstadoEnvio"]', $resp),
            'lines' => $lines,
        ];
    }
}
