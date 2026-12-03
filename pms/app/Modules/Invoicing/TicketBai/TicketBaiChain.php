<?php

namespace App\Modules\Invoicing\TicketBai;

use App\Modules\Invoicing\InvoicingError;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\TicketBaiRecord;
use App\Modules\Properties\Models\LegalEntity;
use DOMDocument;

/**
 * Ficheros TicketBAI de una sociedad. Debe llamarse dentro de la transacción
 * que ya tiene bloqueada la sociedad: así dos facturas simultáneas no pueden
 * encadenar con la misma anterior.
 *
 * Cada alta lleva la serie, número, fecha y los 100 primeros caracteres de la
 * firma de la alta anterior. Las anulaciones no se encadenan.
 */
class TicketBaiChain
{
    public function __construct(private TicketBaiXml $xml) {}

    public function appendAlta(Invoice $invoice): TicketBaiRecord
    {
        [$entity, $territory, $cert] = $this->prepare($invoice);
        $at = now();
        $previous = TicketBaiRecord::with('invoice')->where('legal_entity_id', $entity->id)->where('kind', 'alta')
            ->orderByDesc('sequence')->first();

        $doc = $this->xml->alta($invoice, $previous, $territory, $at);
        $signature = Xades::sign($doc, $cert, $territory, $at);
        $tbaiId = Identifier::tbai($entity->tax_id, $invoice->issue_date, $signature);
        [$series, $number] = TicketBaiXml::splitNumber($invoice->number);

        return $this->store($invoice, 'alta', $territory, $doc, $signature, $tbaiId, $previous?->id,
            Identifier::qrUrl($territory, $tbaiId, $series, $number, TicketBaiXml::amount($invoice->total)));
    }

    public function appendAnulacion(Invoice $invoice): TicketBaiRecord
    {
        [$entity, $territory, $cert] = $this->prepare($invoice);
        $doc = $this->xml->anulacion($invoice, $territory);
        $signature = Xades::sign($doc, $cert, $territory, now());

        return $this->store($invoice, 'anulacion', $territory, $doc, $signature,
            Identifier::tbai($entity->tax_id, $invoice->issue_date, $signature), null, null);
    }

    /**
     * Comprueba la cadena de una sociedad: secuencia sin huecos, cada alta
     * enlaza con la firma de la anterior y todas las firmas son válidas.
     *
     * @return array<int, string> errores (vacío = íntegra)
     */
    public function verify(LegalEntity $entity): array
    {
        $errors = [];
        $sequence = 0;
        $prevAlta = null;
        foreach (TicketBaiRecord::where('legal_entity_id', $entity->id)->orderBy('sequence')->cursor() as $r) {
            if ($r->sequence !== ++$sequence) {
                $errors[] = "Fichero {$r->sequence}: hay un hueco en la secuencia.";
                $sequence = $r->sequence;
            }
            foreach (Xades::verify($r->xml) as $e) {
                $errors[] = "Fichero {$r->sequence}: {$e}";
            }
            if ($r->kind !== 'alta') {
                continue;
            }
            $link = self::chainedSignature($r->xml);
            if ($r->previous_record_id !== $prevAlta?->id || $link !== ($prevAlta ? substr($prevAlta->signature_value, 0, 100) : null)) {
                $errors[] = "Fichero {$r->sequence}: no enlaza con la factura anterior.";
            }
            $prevAlta = $r;
        }

        return $errors;
    }

    /** Firma de la factura anterior que lleva un alta (null si es la primera). */
    public static function chainedSignature(string $xml): ?string
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $node = $doc->getElementsByTagName('SignatureValueFirmaFacturaAnterior')->item(0);

        return $node?->textContent;
    }

    /** @return array{0: LegalEntity, 1: string, 2: Certificate} */
    private function prepare(Invoice $invoice): array
    {
        $entity = $invoice->legalEntity;
        if (! $entity->tax_id) {
            throw new InvoicingError(__('La sociedad no tiene NIF: no se pueden generar ficheros TicketBAI.'));
        }
        if (! in_array($entity->tbai_territory, Territory::ALL, true)) {
            throw new InvoicingError(__('Elige el territorio TicketBAI de :name (Araba, Bizkaia o Gipuzkoa).', ['name' => $entity->name]));
        }

        return [$entity, $entity->tbai_territory, Certificate::forEntity($entity)];
    }

    private function store(Invoice $invoice, string $kind, string $territory, DOMDocument $doc, string $signature, string $tbaiId, ?string $previousId, ?string $qr): TicketBaiRecord
    {
        $last = TicketBaiRecord::where('legal_entity_id', $invoice->legal_entity_id)->orderByDesc('sequence')->lockForUpdate()->value('sequence');

        return TicketBaiRecord::create([
            'legal_entity_id' => $invoice->legal_entity_id,
            'invoice_id' => $invoice->id,
            'kind' => $kind,
            'sequence' => ($last ?? 0) + 1,
            'territory' => $territory,
            'previous_record_id' => $previousId,
            'tbai_id' => $tbaiId,
            'signature_value' => $signature,
            'xml' => $doc->saveXML(),
            'qr_url' => $qr,
            'status' => 'pending',
        ]);
    }
}
