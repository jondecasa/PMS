<?php

namespace App\Modules\Invoicing\Verifactu;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Invoicing\Models\VerifactuRecord;
use App\Modules\Properties\Models\LegalEntity;
use LogicException;

/**
 * Cadena de registros de una sociedad. Debe llamarse dentro de una
 * transacción que ya tenga bloqueada la sociedad (lockForUpdate): así dos
 * facturas simultáneas no pueden enlazar con el mismo registro anterior.
 */
class Chain
{
    public function __construct(private RecordXml $xml) {}

    public function appendAlta(Invoice $invoice): VerifactuRecord
    {
        return $this->append($invoice, 'alta');
    }

    public function appendAnulacion(Invoice $invoice): VerifactuRecord
    {
        return $this->append($invoice, 'anulacion');
    }

    /**
     * Corrección de un registro rechazado por la AEAT. El rechazado no se
     * modifica: se genera otro, encadenado al último de la sociedad, con los
     * datos actuales de la factura y la sociedad y el indicador que toque
     * (Descripción del servicio web, apartados 9.1.3, 9.2.2 y 9.2.3):
     *  - alta rechazada que no existe en la AEAT → Subsanacion=S, RechazoPrevio=X;
     *  - alta rechazada de una factura que la AEAT ya tiene → Subsanacion=S, RechazoPrevio=S;
     *  - anulación rechazada con el alta en la AEAT → RechazoPrevio=S;
     *  - anulación de una factura cuyo alta no llegó a la AEAT → SinRegistroPrevio=S.
     */
    public function appendCorrection(VerifactuRecord $rejected): VerifactuRecord
    {
        $invoice = $rejected->invoice;
        $inAeat = VerifactuRecord::where('invoice_id', $invoice->id)->where('kind', 'alta')->where('status', 'accepted')->exists();
        $flags = $rejected->kind === 'alta'
            ? ['Subsanacion' => 'S', 'RechazoPrevio' => $inAeat ? 'S' : 'X']
            : ($inAeat ? ['RechazoPrevio' => 'S'] : ['SinRegistroPrevio' => 'S']);

        return $this->append($invoice, $rejected->kind, $flags, $rejected);
    }

    /** @param  array<string, string>  $flags */
    private function append(Invoice $invoice, string $kind, array $flags = [], ?VerifactuRecord $corrects = null): VerifactuRecord
    {
        $entity = $invoice->legalEntity;
        if (! $entity->tax_id) {
            throw new LogicException('La sociedad no tiene NIF: no se pueden generar registros Verifactu.');
        }

        $prev = VerifactuRecord::where('legal_entity_id', $entity->id)->orderByDesc('sequence')->lockForUpdate()->first();
        $generatedAt = Format::timestamp(now());
        $date = Format::date($invoice->issue_date);

        $input = $kind === 'alta'
            ? Hasher::altaInput($entity->tax_id, $invoice->number, $date, $invoice->type, Format::amount($invoice->vat_total), Format::amount($invoice->total), $prev?->hash, $generatedAt)
            : Hasher::anulacionInput($entity->tax_id, $invoice->number, $date, $prev?->hash, $generatedAt);
        $hash = Hasher::hash($input);

        $self = ['hash' => $hash, 'generated_at' => $generatedAt];
        $previous = RecordXml::previousData($prev);
        $xml = $kind === 'alta' ? $this->xml->alta($invoice, $self, $previous, $flags) : $this->xml->anulacion($invoice, $self, $previous, $flags);

        return VerifactuRecord::create([
            'legal_entity_id' => $entity->id,
            'invoice_id' => $invoice->id,
            'kind' => $kind,
            'sequence' => ($prev?->sequence ?? 0) + 1,
            'previous_record_id' => $prev?->id,
            'previous_hash' => $prev?->hash,
            'hash' => $hash,
            'generated_at' => $generatedAt,
            'hash_input' => $input,
            'xml' => $xml,
            'status' => 'pending',
            'corrects_record_id' => $corrects?->id,
            'flags' => $flags ? implode(';', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($flags), $flags)) : null,
        ]);
    }

    /**
     * Comprueba la integridad de la cadena de una sociedad: cada huella se
     * recalcula a partir de su cadena de entrada y debe enlazar con la anterior.
     *
     * @return array<int, string> errores encontrados (vacío = íntegra)
     */
    public function verify(LegalEntity $entity): array
    {
        $errors = [];
        $previous = null;
        foreach (VerifactuRecord::where('legal_entity_id', $entity->id)->orderBy('sequence')->cursor() as $r) {
            if (Hasher::hash($r->hash_input) !== $r->hash) {
                $errors[] = "Registro {$r->sequence}: la huella no corresponde a sus datos.";
            }
            if ($r->previous_hash !== $previous?->hash || ! str_contains($r->hash_input, 'Huella='.($previous?->hash ?? '').'&')) {
                $errors[] = "Registro {$r->sequence}: no enlaza con el registro anterior.";
            }
            if ($r->sequence !== ($previous?->sequence ?? 0) + 1) {
                $errors[] = "Registro {$r->sequence}: hay un hueco en la secuencia.";
            }
            $previous = $r;
        }

        return $errors;
    }
}
