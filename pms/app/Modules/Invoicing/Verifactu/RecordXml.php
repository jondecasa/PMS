<?php

namespace App\Modules\Invoicing\Verifactu;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\VerifactuRecord;
use DOMDocument;
use DOMElement;

/**
 * XML de un registro de facturación (RegistroAlta / RegistroAnulacion) según
 * el esquema SuministroInformacion de la AEAT. Es lo que se remite al
 * servicio VERI*FACTU dentro de RegFactuSistemaFacturacion.
 *
 * Pendiente de validar contra el XSD oficial y el entorno de pruebas de la AEAT.
 */
class RecordXml
{
    public const NS = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroInformacion.xsd';

    private DOMDocument $doc;

    /**
     * @param  array{hash: string, generated_at: string}  $self
     * @param  array{tax_id: string, number: string, date: string, hash: string}|null  $previous
     * @param  array{Subsanacion?: string, RechazoPrevio?: string}  $flags  corrección de un registro rechazado
     */
    public function alta(Invoice $invoice, array $self, ?array $previous, array $flags = []): string
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;
        $entity = $invoice->legalEntity;

        $root = $this->el($this->doc, 'RegistroAlta');
        $this->el($root, 'IDVersion', '1.0');
        $id = $this->el($root, 'IDFactura');
        $this->el($id, 'IDEmisorFactura', $entity->tax_id);
        $this->el($id, 'NumSerieFactura', $invoice->number);
        $this->el($id, 'FechaExpedicionFactura', Format::date($invoice->issue_date));
        $this->el($root, 'NombreRazonEmisor', $entity->name);
        foreach (['Subsanacion', 'RechazoPrevio'] as $flag) {
            if (isset($flags[$flag])) {
                $this->el($root, $flag, $flags[$flag]);
            }
        }
        $this->el($root, 'TipoFactura', $invoice->type);

        if ($invoice->isRectification()) {
            $this->el($root, 'TipoRectificativa', 'I'); // por diferencias
            $rect = $this->el($this->el($root, 'FacturasRectificadas'), 'IDFacturaRectificada');
            $this->el($rect, 'IDEmisorFactura', $entity->tax_id);
            $this->el($rect, 'NumSerieFactura', $invoice->rectified->number);
            $this->el($rect, 'FechaExpedicionFactura', Format::date($invoice->rectified->issue_date));
        }

        $this->el($root, 'DescripcionOperacion', mb_substr($invoice->description, 0, 500));

        if ($invoice->type === 'F1' || ($invoice->type === 'R4' && $invoice->customer_tax_id)) {
            $dest = $this->el($this->el($root, 'Destinatarios'), 'IDDestinatario');
            $this->el($dest, 'NombreRazon', $invoice->customer_name);
            if (($invoice->customer_country ?? 'ES') === 'ES') {
                $this->el($dest, 'NIF', $invoice->customer_tax_id);
            } else {
                $otro = $this->el($dest, 'IDOtro');
                $this->el($otro, 'CodigoPais', $invoice->customer_country);
                $this->el($otro, 'IDType', '02'); // NIF-IVA
                $this->el($otro, 'ID', $invoice->customer_tax_id);
            }
        }

        $desglose = $this->el($root, 'Desglose');
        foreach ($invoice->vatBreakdown() as $row) {
            $d = $this->el($desglose, 'DetalleDesglose');
            $this->el($d, 'Impuesto', '01');              // IVA
            $this->el($d, 'ClaveRegimen', '01');          // régimen general
            $this->el($d, 'CalificacionOperacion', 'S1'); // sujeta y no exenta
            $this->el($d, 'TipoImpositivo', Format::amount($row['rate']));
            $this->el($d, 'BaseImponibleOimporteNoSujeto', Format::amount($row['base']));
            $this->el($d, 'CuotaRepercutida', Format::amount($row['vat']));
        }
        // Tasa turística: no sujeta a IVA (N1), sin tipo ni cuota.
        if (bccomp($invoice->notSubjectTotal(), '0', 2) !== 0) {
            $d = $this->el($desglose, 'DetalleDesglose');
            $this->el($d, 'Impuesto', '01');
            $this->el($d, 'ClaveRegimen', '01');
            $this->el($d, 'CalificacionOperacion', 'N1');
            $this->el($d, 'BaseImponibleOimporteNoSujeto', Format::amount($invoice->notSubjectTotal()));
        }

        $this->el($root, 'CuotaTotal', Format::amount($invoice->vat_total));
        $this->el($root, 'ImporteTotal', Format::amount($invoice->total));
        $this->chain($root, $previous);
        $this->system($root);
        $this->el($root, 'FechaHoraHusoGenRegistro', $self['generated_at']);
        $this->el($root, 'TipoHuella', '01');
        $this->el($root, 'Huella', $self['hash']);

        return $this->doc->saveXML($root);
    }

    /**
     * @param  array{hash: string, generated_at: string}  $self
     * @param  array{tax_id: string, number: string, date: string, hash: string}|null  $previous
     * @param  array{SinRegistroPrevio?: string, RechazoPrevio?: string}  $flags
     */
    public function anulacion(Invoice $invoice, array $self, ?array $previous, array $flags = []): string
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;

        $root = $this->el($this->doc, 'RegistroAnulacion');
        $this->el($root, 'IDVersion', '1.0');
        $id = $this->el($root, 'IDFactura');
        $this->el($id, 'IDEmisorFacturaAnulada', $invoice->legalEntity->tax_id);
        $this->el($id, 'NumSerieFacturaAnulada', $invoice->number);
        $this->el($id, 'FechaExpedicionFacturaAnulada', Format::date($invoice->issue_date));
        foreach (['SinRegistroPrevio', 'RechazoPrevio'] as $flag) {
            if (isset($flags[$flag])) {
                $this->el($root, $flag, $flags[$flag]);
            }
        }
        $this->chain($root, $previous);
        $this->system($root);
        $this->el($root, 'FechaHoraHusoGenRegistro', $self['generated_at']);
        $this->el($root, 'TipoHuella', '01');
        $this->el($root, 'Huella', $self['hash']);

        return $this->doc->saveXML($root);
    }

    /** @param  array{tax_id: string, number: string, date: string, hash: string}|null  $previous */
    private function chain(DOMElement $root, ?array $previous): void
    {
        $enc = $this->el($root, 'Encadenamiento');
        if (! $previous) {
            $this->el($enc, 'PrimerRegistro', 'S');

            return;
        }
        $prev = $this->el($enc, 'RegistroAnterior');
        $this->el($prev, 'IDEmisorFactura', $previous['tax_id']);
        $this->el($prev, 'NumSerieFactura', $previous['number']);
        $this->el($prev, 'FechaExpedicionFactura', $previous['date']);
        $this->el($prev, 'Huella', $previous['hash']);
    }

    private function system(DOMElement $root): void
    {
        $s = config('verifactu.software');
        $sys = $this->el($root, 'SistemaInformatico');
        $this->el($sys, 'NombreRazon', $s['producer_name']);
        $this->el($sys, 'NIF', $s['producer_tax_id']);
        $this->el($sys, 'NombreSistemaInformatico', $s['name']);
        $this->el($sys, 'IdSistemaInformatico', $s['id']);
        $this->el($sys, 'Version', $s['version']);
        $this->el($sys, 'NumeroInstalacion', $s['installation']);
        $this->el($sys, 'TipoUsoPosibleSoloVerifactu', $s['only_verifactu']);
        $this->el($sys, 'TipoUsoPosibleMultiOT', $s['multi_tenant']);
        $this->el($sys, 'IndicadorMultiplesOT', $s['multi_ot']);
    }

    private function el(DOMDocument|DOMElement $parent, string $name, ?string $value = null): DOMElement
    {
        $node = $this->doc->createElementNS(self::NS, 'sum1:'.$name);
        if ($value !== null) {
            $node->appendChild($this->doc->createTextNode($value)); // escapa &, <, >
        }
        $parent->appendChild($node);

        return $node;
    }

    /** Datos del registro anterior para el encadenamiento. */
    public static function previousData(?VerifactuRecord $prev): ?array
    {
        if (! $prev) {
            return null;
        }
        $inv = $prev->invoice;

        return [
            'tax_id' => $inv->legalEntity->tax_id,
            'number' => $inv->number,
            'date' => Format::date($inv->issue_date),
            'hash' => $prev->hash,
        ];
    }
}
