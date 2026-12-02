<?php

namespace App\Modules\Invoicing\Verifactu;

use App\Modules\Invoicing\Models\Invoice;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * QR tributario de la factura: enlaza con el servicio de cotejo de la AEAT
 * (nif, numserie, fecha, importe). ISO/IEC 18004, corrección de errores M.
 * En la factura se imprime con la leyenda "VERI*FACTU", entre 30 y 40 mm.
 */
class QrCode
{
    public static function url(Invoice $invoice): string
    {
        return config('verifactu.qr_base_url').'?'.http_build_query([
            'nif' => $invoice->legalEntity->tax_id,
            'numserie' => $invoice->number,
            'fecha' => Format::date($invoice->issue_date),
            'importe' => Format::amount($invoice->total),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function svg(Invoice $invoice, int $size = 160): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd);

        return (new Writer($renderer))->writeString(self::url($invoice), 'UTF-8', ErrorCorrectionLevel::M());
    }
}
