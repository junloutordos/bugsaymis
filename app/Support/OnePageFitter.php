<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mpdf\Mpdf;

/**
 * Forces an mPDF document onto a single page by shrinking its vertical rhythm.
 *
 * mPDF has no "fit to one page" and ignores CSS zoom/transform, so we do it the
 * measure-and-retry way (same idea as WatPdfPaginator): render, check
 * `$mpdf->page`, and if the content spilled over re-render with every
 * font-size / padding / margin / height in the HTML scaled down by a density
 * factor — binary-searching the gentlest factor that fits. Records that already
 * fit render exactly as before (factor 1.0, a single pass).
 *
 * Readability: spacing scales with the factor, fonts scale at 60% of it and are
 * never pushed below FLOOR_PT (anything already smaller is left alone).
 *
 * The search costs ~6 full renders, so the winning step is remembered per
 * (content, page geometry): a repeat render of the same document goes straight
 * to it in one pass. The key is a content hash, so edited content misses and
 * searches afresh; a remembered step that no longer fits falls back to the
 * full search, so a stale entry can only cost time, never a wrong page count.
 */
class OnePageFitter
{
    /** Smallest font size we will shrink to (pt). */
    public const FLOOR_PT = 4.8;

    /** Density steps, gentlest first. */
    private const STEPS = [1.0, 0.96, 0.92, 0.88, 0.84, 0.80, 0.76, 0.72, 0.68, 0.64, 0.60, 0.56, 0.52, 0.48, 0.44, 0.40];

    /** How long a remembered density stays valid. */
    private const REMEMBER_DAYS = 7;

    private const PROPS = 'font-size|line-height|padding(?:-top|-bottom|-left|-right)?|margin(?:-top|-bottom|-left|-right)?|height|max-height|min-height';

    /**
     * @param  Closure():Mpdf              $makeMpdf  builds a fresh, fully configured instance (page size, margins, header/footer)
     * @param  string                      $html      the document body
     * @param  Closure(string):string|null $lean      optional last resort: drops optional notes from the HTML
     * @return string raw PDF bytes
     */
    public static function render(Closure $makeMpdf, string $html, ?Closure $lean = null, string $label = 'pdf'): string
    {
        $attempt = function (string $h, float $k, ?Mpdf $mpdf = null) use ($makeMpdf): array {
            $mpdf ??= $makeMpdf();
            $mpdf->WriteHTML(self::scale($h, $k));

            return [$mpdf, (int) $mpdf->page];
        };

        $probe = $makeMpdf();
        $key = self::cacheKey($probe, $html);

        $remembered = Cache::get($key);
        if (is_int($remembered) && $remembered > 0 && $remembered < count(self::STEPS)) {
            [$mpdf, $pages] = $attempt($html, self::STEPS[$remembered], $probe);
            if ($pages <= 1) {
                return $mpdf->Output('', 'S');
            }
            unset($mpdf);
            $probe = null;
        }

        [$mpdf, $pages] = $attempt($html, 1.0, $probe);
        if ($pages <= 1) {
            return $mpdf->Output('', 'S');
        }
        unset($mpdf);

        $last = count(self::STEPS) - 1;
        [$best, $pages] = $attempt($html, self::STEPS[$last]);

        $leaned = false;
        if ($pages > 1 && $lean) {
            $leanHtml = $lean($html);
            [$best, $pages] = $attempt($leanHtml, self::STEPS[$last]);
            $html = $leanHtml;
            $leaned = true;
        }

        if ($pages > 1) {
            Log::warning("OnePageFitter: {$label} still spans {$pages} pages at the minimum density.");

            return $best->Output('', 'S');
        }

        // $best fits at STEPS[$last]; binary-search the gentlest step that still fits.
        $lo = 1;
        $hi = $last;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            [$m, $p] = $attempt($html, self::STEPS[$mid]);
            if ($p <= 1) {
                $hi = $mid;
                $best = $m;
            } else {
                $lo = $mid + 1;
                unset($m);
            }
        }

        if (! $leaned) {
            Cache::put($key, $hi, now()->addDays(self::REMEMBER_DAYS));
        }

        return $best->Output('', 'S');
    }

    /**
     * Cache key for a document's remembered density: the HTML plus the page
     * geometry the instance was configured with (size and margins), since the
     * same HTML fits differently under a different header/footer.
     */
    public static function cacheKey(Mpdf $mpdf, string $html): string
    {
        $geometry = implode('|', [$mpdf->w, $mpdf->h, $mpdf->tMargin, $mpdf->bMargin, $mpdf->lMargin, $mpdf->rMargin]);

        return 'one-page-fit:'.md5($geometry.'#'.$html);
    }

    /**
     * Scale vertical spacing (and, more gently, fonts) in inline styles and <style>
     * blocks. Widths are left alone so column layouts don't change.
     */
    public static function scale(string $html, float $k): string
    {
        if ($k >= 0.999) {
            return $html;
        }

        $fontK = 1 - (1 - $k) * 0.6;

        return preg_replace_callback(
            '/(?<![\w-])('.self::PROPS.')\s*:\s*([^;"\'}]+)/i',
            function (array $m) use ($k, $fontK) {
                $isFont = strtolower($m[1]) === 'font-size';

                $value = preg_replace_callback('/(-?\d*\.?\d+)(px|pt|mm)\b/', function (array $n) use ($k, $fontK, $isFont) {
                    $v = (float) $n[1];
                    $unit = $n[2];

                    if (! $isFont) {
                        return round($v * $k, 3).$unit;
                    }

                    $pt = match ($unit) {
                        'px' => $v * 0.75,
                        'mm' => $v * 2.8346,
                        default => $v,
                    };
                    $scaled = max(min($pt, self::FLOOR_PT), $pt * $fontK);

                    return round($scaled, 2).'pt';
                }, $m[2]);

                return $m[1].':'.$value;
            },
            $html,
        );
    }
}
