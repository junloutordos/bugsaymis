<?php

namespace App\Services\SubmissionRating;

use App\Models\SubmissionRating\SubmissionRatingReport;
use App\Models\User;
use App\Services\PersonNameFormatter;
use Illuminate\Support\Collection;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A4 landscape Submission Rating Report: one sheet per report, or a quarter bundle of several sheets. */
class SubmissionRatingPdfService
{
    public function __construct(
        private readonly SubmissionRatingReportService $reports,
        private readonly PersonNameFormatter $names,
    ) {}

    /** @param Collection<int, SubmissionRatingReport> $reports */
    public function stream(Collection $reports, string $filenameBase): StreamedResponse
    {
        abort_if($reports->isEmpty(), 404, 'Nothing to print.');

        $sheets = $reports->map(fn (SubmissionRatingReport $r) => $this->sheet($r))->values()->all();
        $html = view('submission-rating.report-pdf', ['sheets' => $sheets])->render();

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
        $mpdf->SetTitle('Submission Rating Report');
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->Output('', 'S');

        $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', $filenameBase).'.pdf';

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => strlen($bytes),
        ]);
    }

    private function sheet(SubmissionRatingReport $r): array
    {
        $sigs = $this->reports->signaturesFor($r);
        $signatory = fn (?User $user, string $stage) => [
            'name' => $user ? $this->names->formal($user) : '',
            'uri' => $sigs[$stage]['uri'] ?? null,
        ];
        $head = $r->preparedBy ?? $r->academicUnit?->head;
        $date = ($r->prepared_at ?? now())->timezone('Asia/Manila')->format('F j, Y');

        return [
            'data' => $this->reports->dataFor($r),
            'status' => $r->status,
            'date' => $date,
            'prepared' => $signatory($head, SubmissionRatingReport::STAGE_PREPARED),
            // Names appear only once that stage has signed; a blank line is left for the pending ones.
            'acidaa' => $signatory($r->acidaaBy, SubmissionRatingReport::STAGE_ACIDAA),
            'cid' => $signatory($r->cidBy, SubmissionRatingReport::STAGE_CID),
        ];
    }
}
