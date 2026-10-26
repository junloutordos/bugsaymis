<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Tiny rendering helpers shared by the GSU QMS-form PDF templates
 * (resources/views/gsu-forms/*). Keeps the Blade files declarative.
 */
class GsuFormUi
{
    /**
     * The school logo as a small data URI. The source PNG is 3000x3000, which mPDF would
     * decode to tens of MB, so it is resampled once and cached in the temp dir.
     */
    public static function logoDataUri(int $px = 160): ?string
    {
        $source = public_path('images/pshslogo.png');
        $cache  = sys_get_temp_dir() . "/atlas-logo-{$px}-" . filemtime($source) . '.png';

        if (! is_file($cache)) {
            $img = @imagecreatefrompng($source);
            if (! $img) {
                return null;
            }
            $small = imagescale($img, $px, $px);
            imagesavealpha($small, true);
            imagepng($small, $cache);
        }

        return 'data:image/png;base64,' . base64_encode(file_get_contents($cache));
    }

    /** Checkbox glyph — drawn with DejaVu so mPDF always has the glyphs. */
    public static function box(bool $on): string
    {
        return '<span class="cb">' . ($on ? '&#9746;' : '&#9744;') . '</span>';
    }

    /** Underscore-style blank ("_____ Approved") carrying a tick when selected. */
    public static function blank(bool $on): string
    {
        return '<span class="blank">&nbsp;&nbsp;' . ($on ? '<span class="cb tick">&#10003;</span>' : '&nbsp;&nbsp;') . '&nbsp;&nbsp;</span>';
    }

    public static function date(mixed $value, string $format = 'F j, Y'): string
    {
        if (empty($value)) {
            return '';
        }
        try {
            return Carbon::parse($value)->format($format);
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /** "08:00" → "8:00 AM"; leaves free-text alone. */
    public static function time(?string $value): string
    {
        if (! $value) {
            return '';
        }
        if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', trim($value))) {
            return Carbon::parse($value)->format('g:i A');
        }

        return $value;
    }

    public static function money(mixed $value): string
    {
        return $value === null || $value === '' ? '' : number_format((float) $value, 2);
    }
}
