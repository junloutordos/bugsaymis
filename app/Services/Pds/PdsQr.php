<?php

namespace App\Services\Pds;

use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Common\ErrorCorrectionLevel;

/** QR as a PNG (GD) — Excel can't embed SVG and the container has no Imagick. */
final class PdsQr
{
    public static function png(string $text, int $modulePx = 6, int $quietModules = 2): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $n = $matrix->getWidth();
        $size = ($n + 2 * $quietModules) * $modulePx;
        $im = imagecreatetruecolor($size, $size);
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefill($im, 0, 0, $white);
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $px = ($x + $quietModules) * $modulePx;
                    $py = ($y + $quietModules) * $modulePx;
                    imagefilledrectangle($im, $px, $py, $px + $modulePx - 1, $py + $modulePx - 1, $black);
                }
            }
        }
        ob_start();
        imagepng($im);
        $bytes = ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }
}
