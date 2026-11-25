<?php

namespace App\Services\Pds;

use Mpdf\Mpdf;

/** The printable PDS: one HTML document (browser preview + print) that mPDF also turns into the downloadable PDF. */
final class PdsPdfService
{
    /** A4 height minus the 8 mm top and bottom margins */
    private const CONTENT_H_MM = 281.0;

    /** Browser print/preview: centre each sheet vertically so the top and bottom margins are equal (measured on the last visible text, so the empty space under the footer row does not count). */
    private const CENTRE_JS = "function centre(){var H=281*96/25.4;document.querySelectorAll('table.pds').forEach(function(t){t.style.marginTop='0';var box=t.getBoundingClientRect(),ink=0,rg=document.createRange();for(var i=t.rows.length-1;i>=0&&!ink;i--){[].forEach.call(t.rows[i].cells,function(c){if(c.textContent.trim()){rg.selectNodeContents(c);var b=rg.getBoundingClientRect().bottom;if(b>ink)ink=b}})}var h=(ink||box.bottom)-box.top;t.style.marginTop=(Math.max(0,(H-h)/2)*25.4/96).toFixed(2)+'mm'})}window.addEventListener('load',centre);window.addEventListener('beforeprint',centre);";

    public function __construct(private readonly PdsSheetHtml $sheets) {}

    /** @param array<string,float> $stretch sheet name => vertical stretch for rows mPDF would otherwise leave short (PDF only)
     *  @param array<string,float> $topOffset sheet name => mm of space above the sheet so top and bottom margins match (PDF only) */
    public function html(PdsForm $form, ?string $photoBinary = null, bool $forPdf = false, array $stretch = [], array $topOffset = []): string
    {
        $pages = $this->sheets->pages($form, $photoBinary, $stretch);
        $body = '';
        foreach ($pages as $i => $p) {
            $last = $i === array_key_last($pages);
            $style = ($last ? '' : 'page-break-after:always;').(($topOffset[$p['sheet']] ?? 0) > 0.05 ? 'padding-top:'.round($topOffset[$p['sheet']], 2).'mm;' : '');
            $body .= '<div class="page"'.($style === '' ? '' : ' style="'.$style.'"').'>'.$p['html'].'</div>';
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Personal Data Sheet — CS Form No. 212 (Revised 2026)</title>'
            .'<style>.g{font-family:dejavusans,\'Segoe UI Symbol\',sans-serif}'
            // mPDF mis-lays tables when given @media/@page/box-sizing rules, so those are browser-only.
            .($forPdf ? '' : '@page{size:A4 portrait;margin:8mm}body{margin:0;font-family:arial,sans-serif}.page{width:194mm;margin:0 auto}.pds td{box-sizing:border-box}'
                .'@media screen{body{background:#e5e7eb;padding:12px}.page{background:#fff;margin:0 auto 12px;box-shadow:0 1px 4px rgba(0,0,0,.25);padding:8mm;width:194mm}}'
                .'@media print{body{background:#fff}.page{box-shadow:none;padding:0}}')
            .'</style></head><body>'.$body
            .($forPdf ? '' : '<script>'.self::CENTRE_JS.'</script>')
            .'</body></html>';
    }

    public function pdf(PdsForm $form, ?string $photoBinary = null): string
    {
        $mpdf = $this->mpdf();
        [$stretch, $offset] = $this->fitToPage($form, $photoBinary);
        $mpdf->WriteHTML($this->html($form, $photoBinary, true, $stretch, $offset));

        return $mpdf->Output('', 'S');
    }

    private function mpdf(): Mpdf
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'P', 'tempDir' => sys_get_temp_dir(),
            'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 8, 'default_font' => 'freesans',
        ]);
        $mpdf->SetTitle('Personal Data Sheet — CS Form No. 212 (Revised 2026)');
        $mpdf->shrink_tables_to_fit = 0;

        return $mpdf;
    }

    /**
     * mPDF sizes rows inside rowspan blocks from their content, so a sheet comes out shorter than the template and the
     * bottom margin ends up bigger than the top. Measure each sheet, stretch the rows it does honour to fill the page, measure
     * again and put half of what is left above the sheet, so the top and bottom margins are equal.
     *
     * @return array{0:array<string,float>,1:array<string,float>} [stretch, topOffset] by sheet name
     */
    private function fitToPage(PdsForm $form, ?string $photoBinary): array
    {
        $stretch = [];
        $offset = [];
        foreach ($this->sheets->pages($form, $photoBinary) as $p) {
            if ($p['nonspan_mm'] <= 0) {
                continue;
            }
            $actual = $this->measure($p['html']);
            $f = ($p['target_mm'] - ($actual - $p['nonspan_mm'])) / $p['nonspan_mm'];
            $stretch[$p['sheet']] = max(1.0, min($f, 1.6));
        }
        foreach ($this->sheets->pages($form, $photoBinary, $stretch) as $p) {
            $offset[$p['sheet']] = max(0.0, (self::CONTENT_H_MM - $this->measure($p['html'])) / 2);
        }

        return [$stretch, $offset];
    }

    /** Height (mm) one sheet's HTML takes in mPDF. */
    private function measure(string $sheetHtml): float
    {
        $m = $this->mpdf();
        $m->WriteHTML('<style>.g{font-family:dejavusans}</style><div>'.$sheetHtml.'</div>');
        $h = $m->y - 8.0;
        unset($m);
        gc_collect_cycles(); // each throw-away mPDF holds several MB; they must not pile up

        return $h;
    }
}
