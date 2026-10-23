<?php

namespace App\Services\HomeroomAttendance;

use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ComplianceReportPdfService
{
    public function render(array $report): StreamedResponse
    {
        $html = view('homeroom-attendance.compliance-report-pdf', ['report' => $report])->render();

        // Same letterhead/footer treatment as the other official PDFs: full-bleed images, margins from their heights.
        $headerPath = public_path('images/report_header.jpeg');
        $footerPath = public_path('images/report_footer.jpeg');
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 210) + 3 : 36;
        $footerMm = ($fInfo ? round(($fInfo[1] / $fInfo[0]) * 210) + 3 : 36) + 4;

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'orientation'   => 'P',
            'margin_top'    => $headerMm,
            'margin_bottom' => $footerMm,
            'margin_left'   => 0,
            'margin_right'  => 0,
            'margin_header' => 0,
            'margin_footer' => 0,
            'tempDir'       => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle('Subject Teacher Attendance Compliance — '.$report['school_year']);
        $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(
            '<div style="width:100%;">'
            .'<img src="'.$footerPath.'" style="width:100%; display:block;">'
            .'<div style="text-align:right; font-size:6.5pt; color:#94a3b8; padding:1mm 10mm 0;">'
            .'Generated '.e($report['generated_at']).' &middot; Page {PAGENO} of {nbpg}'
            .'</div></div>'
        );
        $mpdf->WriteHTML($html);

        $bytes = $mpdf->Output('', 'S');
        $name = 'Subject-Attendance-Compliance_'.preg_replace('/[^A-Za-z0-9]+/', '-', $report['sections'][0]['name'] ?? 'All').'.pdf';
        if (count($report['sections']) > 1) {
            $name = 'Subject-Attendance-Compliance_All-Sections.pdf';
        }

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Content-Length'      => strlen($bytes),
        ]);
    }
}
