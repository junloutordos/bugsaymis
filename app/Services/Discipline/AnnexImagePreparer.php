<?php

namespace App\Services\Discipline;

/**
 * Turns a stored image into a size-bounded JPEG data URI for embedding in the Anecdotal Report PDF.
 * Keeps five phone photos from exhausting mPDF memory, and bakes in EXIF rotation.
 */
class AnnexImagePreparer
{
    public const MAX_EDGE = 1600;

    public function toJpegDataUri(string $binary): ?string
    {
        $src = @imagecreatefromstring($binary);
        if (! $src) {
            return null;
        }

        if (function_exists('exif_read_data') && str_starts_with($binary, "\xFF\xD8")) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($binary));
            $rot = match ($exif['Orientation'] ?? 1) {
                3 => 180, 6 => -90, 8 => 90, default => 0,
            };
            if ($rot !== 0 && ($rotated = imagerotate($src, $rot, 0))) {
                imagedestroy($src);
                $src = $rotated;
            }
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::MAX_EDGE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten PNG transparency
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);

        ob_start();
        imagejpeg($dst, null, 82);
        $jpeg = ob_get_clean();
        imagedestroy($dst);

        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }
}
