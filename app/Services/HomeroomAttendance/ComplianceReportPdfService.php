<?php

namespace App\Services\HomeroomAttendance;

use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ComplianceReportPdfService
{
    public function render(array $report): StreamedResponse
    {
        $html = view('homeroom-attendance.compliance-report-pdf', ['report' => $report])->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'orientation'   => 'P',
            'margin_top'    => 14,
            'margin_bottom' => 14,
            'margin_left'   => 14,
            'margin_right'  => 14,
            'tempDir'       => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle('Subject Teacher Attendance Compliance — '.$report['school_year']);
        $mpdf->SetFooter('Page {PAGENO} of {nb}|Generated '.$report['generated_at'].'|Atlas · Homeroom Advisory');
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
