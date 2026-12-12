<?php

namespace App\Modules\Invoicing\TicketBai;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\TicketBaiRecord;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;

/**
 * Ficheros TicketBAI sin firmar, versión 1.2:
 * - alta: T:TicketBai (urn:ticketbai:emision), con el encadenamiento a la
 *   factura anterior de la sociedad;
 * - anulación: T:AnulaTicketBai (urn:ticketbai:anulacion).
 * Los elementos hijos van sin prefijo (no cualificados), como en el esquema.
 */
class TicketBaiXml
{
    public const VERSION = '1.2';

    public const NS_ALTA = 'urn:ticketbai:emision';

    public const NS_ANULACION = 'urn:ticketbai:anulacion';

    public const NS_ZUZENDU = 'urn:ticketbai:zuzendu-alta';

    private DOMDocument $doc;

    public function alta(Invoice $invoice, ?TicketBaiRecord $previous, string $territory, CarbonInterface $at): DOMDocument
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $entity = $invoice->legalEntity;
        $root = $this->doc->createElementNS(self::NS_ALTA, 'T:TicketBai');
        $this->doc->appendChild($root);

        $this->el($this->el($root, 'Cabecera'), 'IDVersionTBAI', self::VERSION);

        // Sujetos: emisor y, en la factura completa, el destinatario.
        $subjects = $this->el($root, 'Sujetos');
        $this->issuer($subjects, $entity->tax_id, $entity->name);
        $foreign = false;
        if ($invoice->customer_tax_id && $invoice->customer_name) {
            $dest = $this->el($this->el($subjects, 'Destinatarios'), 'IDDestinatario');
            $country = $invoice->customer_country ?: 'ES';
            if ($country === 'ES') {
                $this->el($dest, 'NIF', $invoice->customer_tax_id);
            } else {
                $foreign = true;
                $other = $this->el($dest, 'IDOtro');
                $this->el($other, 'CodigoPais', $country);
                $this->el($other, 'IDType', '02'); // NIF-IVA
                $this->el($other, 'ID', $invoice->customer_tax_id);
            }
            $this->el($dest, 'ApellidosNombreRazonSocial', mb_substr($invoice->customer_name, 0, 120));
            if ($invoice->customer_address) {
                $this->el($dest, 'Direccion', mb_substr($invoice->customer_address, 0, 250));
            }
            $this->el($subjects, 'VariosDestinatarios', 'N');
            $this->el($subjects, 'EmitidaPorTercerosODestinatario', 'N');
        }

        // Factura: cabecera, datos y desglose.
        $factura = $this->el($root, 'Factura');
        $head = $this->el($factura, 'CabeceraFactura');
        [$serie, $num] = self::splitNumber($invoice->number);
        if ($serie !== '') {
            $this->el($head, 'SerieFactura', $serie);
        }
        $this->el($head, 'NumFactura', $num);
        $this->el($head, 'FechaExpedicionFactura', self::date($invoice->issue_date));
        $this->el($head, 'HoraExpedicionFactura', $at->copy()->setTimezone(config('ticketbai.timezone'))->format('H:i:s'));
        $this->el($head, 'FacturaSimplificada', in_array($invoice->type, ['F2', 'R5'], true) ? 'S' : 'N');
        if ($invoice->isRectification()) {
            $rect = $this->el($head, 'FacturaRectificativa');
            $this->el($rect, 'Codigo', $invoice->type); // R4 / R5
            $this->el($rect, 'Tipo', 'I');              // por diferencias
            $orig = $this->el($this->el($head, 'FacturasRectificadasSustituidas'), 'IDFacturaRectificadaSustituida');
            [$os, $on] = self::splitNumber($invoice->rectified->number);
            if ($os !== '') {
                $this->el($orig, 'SerieFactura', $os);
            }
            $this->el($orig, 'NumFactura', $on);
            $this->el($orig, 'FechaExpedicionFactura', self::date($invoice->rectified->issue_date));
        }

        $data = $this->el($factura, 'DatosFactura');
        $this->el($data, 'DescripcionFactura', mb_substr($invoice->description, 0, 250));
        $details = $this->el($data, 'DetallesFactura');
        foreach ($invoice->lines as $l) {
            $d = $this->el($details, 'IDDetalleFactura');
            $this->el($d, 'DescripcionDetalle', mb_substr($l->description, 0, 250));
            $this->el($d, 'Cantidad', self::amount($l->quantity));
            // Precio unitario sin IVA; importe de la línea con IVA.
            $qty = (float) $l->quantity ?: 1.0;
            $this->el($d, 'ImporteUnitario', number_format((float) $l->base / $qty, 8, '.', ''));
            $this->el($d, 'ImporteTotal', self::amount($l->amount));
        }
        $this->el($data, 'ImporteTotalFactura', self::amount($invoice->total));
        $this->el($this->el($this->el($data, 'Claves'), 'IDClave'), 'ClaveRegimenIvaOpTrascendencia', '01'); // régimen general

        // Desglose: con destinatario extranjero, por tipo de operación (prestación de servicios).
        $breakdown = $this->el($factura, 'TipoDesglose');
        $parent = $foreign
            ? $this->el($this->el($breakdown, 'DesgloseTipoOperacion'), 'PrestacionServicios')
            : $this->el($breakdown, 'DesgloseFactura');
        $rows = $invoice->vatBreakdown();
        if ($rows) {
            $noExenta = $this->el($this->el($this->el($parent, 'Sujeta'), 'NoExenta'), 'DetalleNoExenta');
            $this->el($noExenta, 'TipoNoExenta', 'S1');
            $iva = $this->el($noExenta, 'DesgloseIVA');
            foreach ($rows as $row) {
                $d = $this->el($iva, 'DetalleIVA');
                $this->el($d, 'BaseImponible', self::amount($row['base']));
                $this->el($d, 'TipoImpositivo', self::amount($row['rate']));
                $this->el($d, 'CuotaImpuesto', self::amount($row['vat']));
                $this->el($d, 'OperacionEnRecargoDeEquivalenciaORegimenSimplificado', 'N');
            }
        }
        // Tasa turística: no sujeta a IVA (causa «otros»).
        if (bccomp($invoice->notSubjectTotal(), '0', 2) !== 0) {
            $d = $this->el($this->el($parent, 'NoSujeta'), 'DetalleNoSujeta');
            $this->el($d, 'Causa', 'OT');
            $this->el($d, 'Importe', self::amount($invoice->notSubjectTotal()));
        }

        // Huella: encadenamiento con la factura anterior y software.
        $huella = $this->el($root, 'HuellaTBAI');
        if ($previous) {
            $prevInvoice = $previous->invoice;
            $chain = $this->el($huella, 'EncadenamientoFacturaAnterior');
            [$ps, $pn] = self::splitNumber($prevInvoice->number);
            if ($ps !== '') {
                $this->el($chain, 'SerieFacturaAnterior', $ps);
            }
            $this->el($chain, 'NumFacturaAnterior', $pn);
            $this->el($chain, 'FechaExpedicionFacturaAnterior', self::date($prevInvoice->issue_date));
            $this->el($chain, 'SignatureValueFirmaFacturaAnterior', mb_substr($previous->signature_value, 0, 100));
        }
        $this->software($huella, $territory);

        return $this->doc;
    }

    public function anulacion(Invoice $invoice, string $territory): DOMDocument
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $entity = $invoice->legalEntity;
        $root = $this->doc->createElementNS(self::NS_ANULACION, 'T:AnulaTicketBai');
        $this->doc->appendChild($root);

        $this->el($this->el($root, 'Cabecera'), 'IDVersionTBAI', self::VERSION);
        $id = $this->el($root, 'IDFactura');
        $this->issuer($id, $entity->tax_id, $entity->name);
        $head = $this->el($id, 'CabeceraFactura');
        [$serie, $num] = self::splitNumber($invoice->number);
        if ($serie !== '') {
            $this->el($head, 'SerieFactura', $serie);
        }
        $this->el($head, 'NumFactura', $num);
        $this->el($head, 'FechaExpedicionFactura', self::date($invoice->issue_date));
        $this->software($this->el($root, 'HuellaTBAI'), $territory);

        return $this->doc;
    }

    /**
     * Fichero de subsanación del servicio Zuzendu (Araba y Gipuzkoa) para un
     * alta rechazada: SubsanacionModificacionTicketBAI con Accion SUBSANAR.
     * Sujetos y Factura se generan de nuevo con los datos y el programa
     * actuales (misma hora de expedición); HuellaTBAI es la del fichero
     * original y SignatureValueFirmaFactura, los 100 primeros caracteres de su
     * firma. No se firma: va con el certificado en la conexión.
     */
    public function subsanacion(Invoice $invoice, TicketBaiRecord $original, string $territory): DOMDocument
    {
        $orig = new DOMDocument;
        $orig->loadXML($original->xml);
        $time = $orig->getElementsByTagName('HoraExpedicionFactura')->item(0)?->textContent ?? '00:00:00';
        $at = \Carbon\Carbon::parse($invoice->issue_date->format('Y-m-d').' '.$time, config('ticketbai.timezone'));
        $fresh = $this->alta($invoice, null, $territory, $at);

        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $root = $this->doc->createElementNS(self::NS_ZUZENDU, 'T:SubsanacionModificacionTicketBAI');
        $this->doc->appendChild($root);
        $head = $this->el($root, 'Cabecera');
        $this->el($head, 'IDVersion', '1.0');
        $this->el($head, 'Accion', 'SUBSANAR');
        foreach (['Sujetos' => $fresh, 'Factura' => $fresh, 'HuellaTBAI' => $orig] as $name => $source) {
            $root->appendChild($this->doc->importNode($source->getElementsByTagName($name)->item(0), true));
        }
        $this->el($root, 'SignatureValueFirmaFactura', substr($original->signature_value, 0, 100));

        return $this->doc;
    }

    /**
     * Serie y número por separado: «PAJ-S2026-000123» -> [«PAJ-S2026», «000123»].
     *
     * @return array{0: string, 1: string}
     */
    public static function splitNumber(string $number): array
    {
        return preg_match('/^(.+)-(\d+)$/', $number, $m) ? [$m[1], $m[2]] : ['', $number];
    }

    public static function date(CarbonInterface $d): string
    {
        return $d->format('d-m-Y');
    }

    public static function amount(string|float|int $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    private function issuer(DOMElement $parent, string $taxId, string $name): void
    {
        $e = $this->el($parent, 'Emisor');
        $this->el($e, 'NIF', $taxId);
        $this->el($e, 'ApellidosNombreRazonSocial', mb_substr($name, 0, 120));
    }

    private function software(DOMElement $huella, string $territory): void
    {
        $s = config('ticketbai.software');
        $sw = $this->el($huella, 'Software');
        $this->el($sw, 'LicenciaTBAI', ($s['licenses'][$territory] ?? null) ?: 'PENDIENTE');
        $this->el($this->el($sw, 'EntidadDesarrolladora'), 'NIF', $s['developer_tax_id']);
        $this->el($sw, 'Nombre', $s['name']);
        $this->el($sw, 'Version', $s['version']);
    }

    private function el(DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $node = $this->doc->createElement($name);
        if ($value !== null) {
            $node->appendChild($this->doc->createTextNode($value)); // escapa &, <, >
        }
        $parent->appendChild($node);

        return $node;
    }
}
