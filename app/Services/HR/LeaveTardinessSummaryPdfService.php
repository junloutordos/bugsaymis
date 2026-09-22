<?php

namespace App\Services\HR;

use Illuminate\Support\Collection;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveTardinessSummaryPdfService
{
    public function render(Collection $rows, string $monthLabel, string $monthKey): StreamedResponse
    {
        $html = view('hr.leave-tardiness-summary-pdf', [
            'rows'       => $rows,
            'monthLabel' => $monthLabel,
        ])->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'orientation'   => 'L',
            'margin_top'    => 12,
            'margin_bottom' => 12,
            'tempDir'       => sys_get_temp_dir(),
        ]);

        $mpdf->SetTitle('Lates & Undertime Deduction Summary — '.$monthLabel);
        $mpdf->WriteHTML($html);

        $pdfBytes = $mpdf->Output('', 'S');
        $filename = "lates-undertime-{$monthKey}.pdf";

        return response()->streamDownload(
            fn () => print ($pdfBytes),
            $filename,
            ['Content-Type' => 'application/pdf']
        );
    }
}
