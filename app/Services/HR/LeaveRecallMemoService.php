<?php

namespace App\Services\HR;

use App\Models\HR\LeaveRecall;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/** The written recall order: a memorandum from the Campus Director stating the exigency and the exact dates recalled. */
class LeaveRecallMemoService
{
    public function __construct(
        private DigitalSignatureService $signatures,
        private PersonNameFormatter $names,
    ) {}

    public function html(LeaveRecall $recall): string
    {
        $recall->loadMissing(['leaveApplication.user.division', 'leaveApplication.leaveType', 'recommendedBy', 'decidedBy']);
        $leave = $recall->leaveApplication;
        $decider = $recall->decidedBy;

        return view('hr.leave-recall.memo', [
            'recall'       => $recall,
            'leaveType'    => $leave->leaveType?->name ?? 'Leave',
            'employeeName' => $this->names->formal($leave->user),
            'division'     => $leave->user->division?->division_name,
            'chiefName'    => $recall->recommendedBy ? $this->names->formal($recall->recommendedBy) : null,
            'directorName' => $decider ? $this->names->formal($decider) : 'CAMPUS DIRECTOR',
            'signatureUri' => $decider ? $this->signatures->getSignatureDataUri($decider) : null,
            'dates'        => collect((array) $recall->dates)->map(fn ($d) => Carbon::parse($d)->format('F j, Y').' ('.Carbon::parse($d)->format('l').')')->all(),
            'issuedOn'     => ($recall->decided_at ?? now())->format('F j, Y'),
        ])->render();
    }

    /** Builds the PDF, stores it on S3 and records the path; returns the S3 key. */
    public function generate(LeaveRecall $recall): string
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4',
            'margin_left' => 22, 'margin_right' => 22, 'margin_top' => 42, 'margin_bottom' => 24,
            'margin_header' => 0, 'margin_footer' => 0,
            'tempDir' => sys_get_temp_dir(),
            'fontdata' => (new FontVariables)->getDefaults()['fontdata'],
            'fontDir' => (new ConfigVariables)->getDefaults()['fontDir'],
        ]);
        $mpdf->SetTitle('Recall from Leave — '.$recall->recall_no);
        $mpdf->SetHTMLHeader('<img src="'.public_path('images/report_header.jpeg').'" style="width:100%;display:block;">');
        $mpdf->SetHTMLFooter('<img src="'.public_path('images/report_footer.jpeg').'" style="width:100%;display:block;">');
        $mpdf->WriteHTML($this->html($recall));

        $path = "leave-recalls/{$recall->recall_no}.pdf";
        Storage::disk('s3')->put($path, $mpdf->Output('', 'S'), ['ContentType' => 'application/pdf']);
        $recall->update(['memo_path' => $path]);

        return $path;
    }

    /** The stored memorandum's bytes; built first if it was never generated. */
    public function stream(LeaveRecall $recall): string
    {
        $path = $recall->memo_path;
        if (! $path || ! Storage::disk('s3')->exists($path)) {
            $path = $this->generate($recall);
        }

        return Storage::disk('s3')->get($path);
    }
}
