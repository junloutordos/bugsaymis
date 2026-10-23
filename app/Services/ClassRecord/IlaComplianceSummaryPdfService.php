<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\IlaComplianceSummary;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\PersonNameFormatter;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A4 landscape Summary of ILA Compliance, same letterhead/footer as the ILA Monitoring Report. */
class IlaComplianceSummaryPdfService
{
    public function __construct(
        private readonly IlaComplianceSummaryService $summaries,
        private readonly PersonNameFormatter $names,
    ) {}

    public function stream(SchoolYear $sy, int $sectionId, int $quarter): StreamedResponse
    {
        $summary = $this->summaries->find($sy->id, $sectionId, $quarter);
        $data = $this->summaries->dataFor($sy->id, $sectionId, $quarter, $summary);
        $sigs = $this->summaries->signaturesFor($summary);

        $acidaa = $summary?->preparedBy ?? $this->summaries->acidaaFor($sy->id);
        $cid = $summary?->cidBy ?? $this->summaries->cidChiefFor($sy->id);
        $director = $summary?->directorBy ?? $this->summaries->directorFor();
        $signatory = fn ($user, string $stage, string $position) => [
            'name' => $user ? $this->names->formal($user) : '',
            'position' => $position,
            'uri' => $sigs[$stage]['uri'] ?? null,
        ];

        $html = view('class-record.ila-summary-pdf', [
            'data' => $data,
            'schoolYear' => $sy->name,
            'prepared' => $signatory($acidaa, IlaComplianceSummary::STAGE_PREPARED, 'ACIDAA'),
            'cid' => $signatory($cid, IlaComplianceSummary::STAGE_CID, 'CID Chief'),
            'director' => $signatory($director, IlaComplianceSummary::STAGE_DIRECTOR, 'Campus Director'),
        ])->render();

        $headerPath = public_path('images/report_header_landscape.jpg');
        $footerPath = public_path('images/report_footer_landscape.jpg');
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 297) + 3 : 28;
        $footerMm = ($fInfo ? round(($fInfo[1] / $fInfo[0]) * 297) + 3 : 28) + 4;
        $generatedAt = now()->timezone('Asia/Manila')->format('F j, Y g:i A');

        \App\Support\MemoryLimit::atLeast('256M');

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'L',
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => $headerMm, 'margin_bottom' => $footerMm,
            'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(
            '<div style="width:100%;"><img src="'.$footerPath.'" style="width:100%; display:block;">'
            .'<div style="text-align:right; font-size:6.5pt; color:#94a3b8; padding:1mm 10mm 0;">'
            .'Generated on '.$generatedAt.' &middot; Page {PAGENO} of {nbpg}</div></div>'
        );
        $mpdf->SetTitle('Summary of ILA Compliance — '.$data['section_label'].' — Q'.$quarter);
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->Output('', 'S');

        $filename = 'ILA_Compliance_Summary_'.preg_replace('/[^A-Za-z0-9_-]/', '_', $data['section_label'])."_Q{$quarter}.pdf";

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => strlen($bytes),
        ]);
    }
}
