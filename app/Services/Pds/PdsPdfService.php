<?php

namespace App\Services\Pds;

use Mpdf\Mpdf;

/** The printable PDS: one HTML document (browser preview + print) that mPDF also turns into the downloadable PDF. */
final class PdsPdfService
{
    public function __construct(private readonly PdsSheetHtml $sheets) {}

    public function html(PdsForm $form, ?string $photoBinary = null, bool $forPdf = false): string
    {
        $pages = $this->sheets->pages($form, $photoBinary);
        $body = '';
        foreach ($pages as $i => $p) {
            $last = $i === array_key_last($pages);
            $body .= '<div class="page"'.($last ? '' : ' style="page-break-after:always"').'>'.$p['html'].'</div>';
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Personal Data Sheet — CS Form No. 212 (Revised 2026)</title>'
            .'<style>.g{font-family:dejavusans,\'Segoe UI Symbol\',sans-serif}'
            // mPDF mis-lays tables when given @media/@page/box-sizing rules, so those are browser-only.
            .($forPdf ? '' : '@page{size:A4 portrait;margin:8mm}body{margin:0;font-family:arial,sans-serif}.page{width:194mm;margin:0 auto}.pds td{box-sizing:border-box}'
                .'@media screen{body{background:#e5e7eb;padding:12px}.page{background:#fff;margin:0 auto 12px;box-shadow:0 1px 4px rgba(0,0,0,.25);padding:8mm;width:194mm}}'
                .'@media print{body{background:#fff}.page{box-shadow:none;padding:0}}')
            .'</style></head><body>'.$body.'</body></html>';
    }

    public function pdf(PdsForm $form, ?string $photoBinary = null): string
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'P', 'tempDir' => sys_get_temp_dir(),
            'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 8, 'default_font' => 'freesans',
        ]);
        $mpdf->SetTitle('Personal Data Sheet — CS Form No. 212 (Revised 2026)');
        $mpdf->shrink_tables_to_fit = 0;
        $mpdf->WriteHTML($this->html($form, $photoBinary, true));

        return $mpdf->Output('', 'S');
    }
}
