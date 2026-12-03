<?php

namespace App\Modules\Invoicing\TicketBai;

use App\Modules\Invoicing\InvoicingError;
use App\Modules\Invoicing\Models\TicketBaiRecord;
use App\Modules\Properties\Models\LegalEntity;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Envío de un fichero TicketBAI a la hacienda foral, con el certificado de la
 * sociedad en la conexión (TLS con certificado de cliente).
 *
 * - Araba y Gipuzkoa: POST del fichero firmado tal cual. Respuesta XML
 *   (TicketBaiResponse): Salida/Estado «00» = recibido.
 * - Bizkaia: el fichero va en base64 dentro del LROE (modelo 240, capítulo 1,
 *   subcapítulo 1.1), comprimido con gzip, con las cabeceras eus-bizkaia-n3-*.
 *   La cabecera eus-bizkaia-n3-tipo-respuesta dice si es correcto.
 */
class Sender
{
    private const LROE_NS = 'https://www.batuz.eus/fitxategiak/batuz/LROE/esquemas/';

    /** @return array{status: 'accepted'|'rejected', code: ?string, message: string} */
    public function send(TicketBaiRecord $record, LegalEntity $entity): array
    {
        $cert = Certificate::forEntity($entity);
        $pass = bin2hex(random_bytes(16));
        $pem = tempnam(sys_get_temp_dir(), 'tbai');
        file_put_contents($pem, $cert->pemBundle($pass));
        chmod($pem, 0600);

        try {
            $http = Http::withOptions(['cert' => [$pem, $pass]])->timeout(config('ticketbai.timeout'));
            $url = Territory::endpoint($record->territory, $record->kind);

            if ($record->territory === 'bizkaia') {
                return $this->bizkaia($http, $url, $record, $entity);
            }

            $response = $http->withHeaders(['Expect' => ''])->withBody($record->xml, 'application/xml;charset=UTF-8')->post($url);

            return $this->forumResponse($response);
        } finally {
            @unlink($pem);
        }
    }

    /** Respuesta de Araba y Gipuzkoa. */
    private function forumResponse(Response $response): array
    {
        if ($response->status() !== 200) {
            return ['status' => 'rejected', 'code' => 'HTTP '.$response->status(), 'message' => mb_substr($response->body(), 0, 1000)];
        }
        $xp = self::xpath($response->body());
        if (! $xp) {
            return ['status' => 'rejected', 'code' => null, 'message' => __('Respuesta no válida de la hacienda foral.')];
        }
        $estado = trim((string) $xp->evaluate('string(//*[local-name()="Salida"]/*[local-name()="Estado"])'));
        $csv = trim((string) $xp->evaluate('string(//*[local-name()="Salida"]/*[local-name()="CSV"])')) ?: null;
        $errors = [];
        foreach ($xp->query('//*[local-name()="ResultadosValidacion"]') as $r) {
            $errors[] = trim($xp->evaluate('string(*[local-name()="Codigo"])', $r).' '.$xp->evaluate('string(*[local-name()="Descripcion"])', $r));
        }

        return $estado === '00'
            ? ['status' => 'accepted', 'code' => $csv, 'message' => $errors ? __('Recibido con avisos: :errors', ['errors' => implode(' · ', $errors)]) : __('Recibido.')]
            : ['status' => 'rejected', 'code' => $estado ?: null, 'message' => $errors ? implode(' · ', $errors) : __('Rechazado.')];
    }

    private function bizkaia($http, string $url, TicketBaiRecord $record, LegalEntity $entity): array
    {
        if (self::isNaturalPerson($entity->tax_id)) {
            throw new InvoicingError(__('En Bizkaia, las personas físicas presentan el modelo 140 (LROE). Kaku por ahora solo envía el modelo 240 de sociedades.'));
        }
        $year = $record->invoice->issue_date->format('Y');
        $lroe = $this->lroe($record, $entity, $year);
        $data = json_encode([
            'con' => 'LROE',
            'apa' => '1.1',
            'inte' => ['nif' => $entity->tax_id, 'nrs' => $entity->name],
            'drs' => ['mode' => '240', 'ejer' => $year],
        ]);

        $response = $http->withHeaders([
            'Accept-Encoding' => 'gzip',
            'Content-Encoding' => 'gzip',
            'eus-bizkaia-n3-version' => '1.0',
            'eus-bizkaia-n3-content-type' => 'application/xml',
            'eus-bizkaia-n3-data' => $data,
            'Expect' => '',
        ])->withBody(gzencode($lroe), 'application/octet-stream')->post($url);

        $type = $response->header('eus-bizkaia-n3-tipo-respuesta');
        $message = $response->header('eus-bizkaia-n3-mensaje-respuesta');
        if ($response->status() === 200 && $type === 'Correcto') {
            return ['status' => 'accepted', 'code' => $response->header('eus-bizkaia-n3-identificativo') ?: null, 'message' => __('Recibido.')];
        }

        $body = $response->body();
        if (str_starts_with($body, "\x1f\x8b")) {
            $body = (string) @gzdecode($body);
        }
        $errors = [];
        if ($xp = self::xpath($body)) {
            foreach ($xp->query('//*[local-name()="SituacionRegistro"]') as $s) {
                $errors[] = trim($xp->evaluate('string(*[local-name()="CodigoErrorRegistro"])', $s).' '.$xp->evaluate('string(*[local-name()="DescripcionErrorRegistroES"])', $s));
            }
        }
        $errors = array_filter($errors);

        return ['status' => 'rejected', 'code' => $response->header('eus-bizkaia-n3-codigo-respuesta') ?: ($type ?: 'HTTP '.$response->status()),
            'message' => implode(' · ', array_filter([$message, ...$errors])) ?: __('Rechazado.')];
    }

    /** Petición LROE 240 (facturas emitidas con software garante): alta o anulación. */
    public function lroe(TicketBaiRecord $record, LegalEntity $entity, string $year): string
    {
        $alta = $record->kind === 'alta';
        $root = $alta ? 'LROEPJ240FacturasEmitidasConSGAltaPeticion' : 'LROEPJ240FacturasEmitidasConSGAnulacionPeticion';
        $xsd = $alta ? 'LROE_PJ_240_1_1_FacturasEmitidas_ConSG_AltaPeticion_V1_0_2.xsd' : 'LROE_PJ_240_1_1_FacturasEmitidas_ConSG_AnulacionPeticion_V1_0_0.xsd';

        $doc = new DOMDocument('1.0', 'UTF-8');
        $r = $doc->createElementNS(self::LROE_NS.$xsd, 'lrpjfecsgap:'.$root);
        $doc->appendChild($r);
        $add = function ($parent, string $name, ?string $value = null) use ($doc) {
            $el = $doc->createElement($name);
            if ($value !== null) {
                $el->appendChild($doc->createTextNode($value));
            }

            return $parent->appendChild($el);
        };
        $head = $add($r, 'Cabecera');
        $add($head, 'Modelo', '240');
        $add($head, 'Capitulo', '1');
        $add($head, 'Subcapitulo', '1.1');
        $add($head, 'Operacion', $alta ? 'A00' : 'AN0');
        $add($head, 'Version', '1.0');
        $add($head, 'Ejercicio', $year);
        $obligado = $add($head, 'ObligadoTributario');
        $add($obligado, 'NIF', $entity->tax_id);
        $add($obligado, 'ApellidosNombreRazonSocial', mb_substr($entity->name, 0, 120));
        $add($add($add($r, 'FacturasEmitidas'), 'FacturaEmitida'), $alta ? 'TicketBai' : 'AnulacionTicketBai', base64_encode($record->xml));

        return $doc->saveXML();
    }

    /** NIF de persona física (DNI o NIE), que en Bizkaia va por el modelo 140. */
    public static function isNaturalPerson(?string $taxId): bool
    {
        return (bool) preg_match('/^([0-9]|[XYZKLM])/i', (string) $taxId);
    }

    private static function xpath(string $xml): ?DOMXPath
    {
        $doc = new DOMDocument;

        return $xml !== '' && @$doc->loadXML($xml) ? new DOMXPath($doc) : null;
    }
}
