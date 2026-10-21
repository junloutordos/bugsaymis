<?php

namespace Tests\Unit\Support;

use App\Support\OnePageFitter;
use Illuminate\Support\Facades\Cache;
use Mpdf\Mpdf;
use Tests\TestCase;

class OnePageFitterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** A factory that counts how many full mPDF renders the fitter performs. */
    private function counting(int &$renders): \Closure
    {
        $make = $this->makeMpdf();

        return function () use (&$renders, $make) {
            $renders++;

            return $make();
        };
    }

    private function makeMpdf(): \Closure
    {
        return fn () => new Mpdf([
            'mode' => 'utf-8', 'format' => 'A3', 'orientation' => 'L',
            'margin_top' => 40, 'margin_bottom' => 40, 'tempDir' => sys_get_temp_dir(),
        ]);
    }

    private function pageCount(string $bytes): int
    {
        return preg_match_all('/\/Type\s*\/Page[^s]/', $bytes);
    }

    private function table(int $rows): string
    {
        $out = '<body style="font-size:7pt"><table style="width:100%;border-collapse:collapse;font-size:6.5pt;">';
        for ($i = 1; $i <= $rows; $i++) {
            $out .= '<tr><td style="padding:2px 2px;border:0.4pt solid #999;">Student '.$i.'</td><td style="padding:1px 2px;">90.00%</td></tr>';
        }

        return $out.'</table></body>';
    }

    public function test_content_that_already_fits_is_untouched(): void
    {
        $html = $this->table(10);

        $this->assertSame($html, OnePageFitter::scale($html, 1.0));
        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->makeMpdf(), $html)));
    }

    public function test_long_tables_are_shrunk_onto_a_single_page(): void
    {
        // 60 rows (a very large section) spills past one A3-landscape page at normal density
        $html = $this->table(60);

        $m = ($this->makeMpdf())();
        $m->WriteHTML($html);
        $this->assertGreaterThan(1, (int) $m->page, 'precondition: unscaled content spans several pages');

        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->makeMpdf(), $html)));
    }

    public function test_page_counter_sees_multiple_pages(): void
    {
        $m = ($this->makeMpdf())();
        $m->WriteHTML($this->table(200));

        $this->assertGreaterThan(1, $this->pageCount($m->Output('', 'S')));
    }

    public function test_scaling_never_pushes_fonts_below_the_floor_but_leaves_smaller_ones_alone(): void
    {
        $out = OnePageFitter::scale('<td style="font-size:6.5pt;padding:2px 4px;margin-top:10px">x</td><i style="font-size:4pt">y</i>', 0.4);

        $this->assertStringContainsString('font-size:'.OnePageFitter::FLOOR_PT.'pt', $out);
        $this->assertStringContainsString('font-size:4pt', $out);
        $this->assertStringContainsString('padding:0.8px 1.6px', $out);
        $this->assertStringContainsString('margin-top:4px', $out);
    }

    public function test_widths_and_unitless_line_heights_are_not_scaled(): void
    {
        $out = OnePageFitter::scale('<th style="width:40mm;line-height:1.5;height:18mm">x</th>', 0.5);

        $this->assertStringContainsString('width:40mm', $out);
        $this->assertStringContainsString('line-height:1.5', $out);
        $this->assertStringContainsString('height:9mm', $out);
    }

    public function test_lean_fallback_drops_optional_notes_when_density_alone_is_not_enough(): void
    {
        $note = '<!--fit-optional-->'.str_repeat('<p style="font-size:5.5pt">grading scale note</p>', 600).'<!--/fit-optional-->';
        $html = $this->table(10).$note;

        $lean = fn (string $h) => preg_replace('/<!--fit-optional-->.*?<!--\/fit-optional-->/s', '', $h);

        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->makeMpdf(), $html, $lean)));
    }

    public function test_a_repeat_render_of_the_same_content_reuses_the_winning_density_in_one_pass(): void
    {
        $html = $this->table(60);

        $first = 0;
        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->counting($first), $html)));
        $this->assertGreaterThan(2, $first, 'precondition: the first render has to search for a density');

        $second = 0;
        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->counting($second), $html)));
        $this->assertSame(1, $second, 'a repeat render must not search again');
    }

    public function test_changed_content_does_not_reuse_a_cached_density(): void
    {
        $renders = 0;
        OnePageFitter::render($this->counting($renders), $this->table(60));

        $renders = 0;
        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->counting($renders), $this->table(66))));
        $this->assertGreaterThan(2, $renders, 'new content must search for its own density');
    }

    public function test_a_cached_density_that_no_longer_fits_falls_back_to_the_full_search(): void
    {
        $html = $this->table(60);
        $probe = ($this->makeMpdf())();
        Cache::put(OnePageFitter::cacheKey($probe, $html), 1, 3600); // 0.96 — far too gentle for 60 rows

        $renders = 0;
        $this->assertSame(1, $this->pageCount(OnePageFitter::render($this->counting($renders), $html)));
    }

    public function test_content_that_fits_at_full_density_is_not_cached(): void
    {
        $html = $this->table(10);
        OnePageFitter::render($this->makeMpdf(), $html);

        $this->assertNull(Cache::get(OnePageFitter::cacheKey(($this->makeMpdf())(), $html)));
    }
}
