<?php

namespace App\Modules\Invoicing\TicketBai;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\CarbonInterface;

/**
 * Identificador TicketBAI y QR de cotejo.
 *
 * Identificador: TBAI-<NIF>-<ddmmaa>-<13 primeros caracteres de la firma>-<CRC>,
 * donde el CRC-8 se calcula sobre todo lo anterior, guion final incluido.
 * QR: <servicio del territorio>?id=..&s=..&nf=..&i=..&cr=<CRC de la URL anterior>.
 */
final class Identifier
{
    public static function tbai(string $taxId, CarbonInterface $issueDate, string $signatureValue): string
    {
        $code = sprintf('TBAI-%s-%s-%s-', $taxId, $issueDate->format('dmy'), substr($signatureValue, 0, 13));

        return $code.Crc8::code($code);
    }

    public static function qrUrl(string $territory, string $tbaiId, string $series, string $number, string $total): string
    {
        $url = Territory::qrBase($territory).'?'.sprintf('id=%s&s=%s&nf=%s&i=%s',
            rawurlencode($tbaiId), rawurlencode($series), rawurlencode($number), rawurlencode($total));

        return $url.'&cr='.Crc8::code($url);
    }

    /** QR en SVG (ISO/IEC 18004, corrección M). En la factura va con el identificador debajo. */
    public static function svg(string $url, int $size = 160): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd);

        return (new Writer($renderer))->writeString($url, 'UTF-8', ErrorCorrectionLevel::M());
    }
}
