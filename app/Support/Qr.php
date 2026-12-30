<?php

namespace App\Support;

use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class Qr
{
    /** Renders a QR code as an inline SVG data URI (no GD required). */
    public static function svgDataUri(string $data): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'svgAddXmlHeader' => false,
            'svgViewBoxSize' => true,
        ]);

        return (string) (new QRCode($options))->render($data);
    }
}
