<?php

namespace App\Services\Rewards;

use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class PraiseAnnualReportPdfService
{
    public function __construct(private PraiseAnnualReportService $reportService)
    {
    }

    public function generate(int $year): string
    {
        $report = $this->reportService->compile($year);

        $html = view('rewards.praise.annual-report', ['report' => $report])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 18,
            'margin_right' => 18,
            'margin_top' => 18,
            'margin_bottom' => 18,
            'tempDir' => sys_get_temp_dir(),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'],
            'fontDir' => (new ConfigVariables)->getDefaults()['fontDir'],
        ]);

        $mpdf->SetTitle("PRAISE Annual Report — CY {$year}");
        $mpdf->WriteHTML($html);

        $content = $mpdf->Output('', 'S');
        $path = "rewards/praise/annual-reports/praise-annual-report-{$year}.pdf";
        Storage::disk('s3')->put($path, $content, ['ContentType' => 'application/pdf']);

        return $path;
    }
}
