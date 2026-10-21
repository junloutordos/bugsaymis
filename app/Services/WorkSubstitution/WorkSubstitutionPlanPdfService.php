<?php

namespace App\Services\WorkSubstitution;

use App\Models\WorkSubstitution\WorkSubstitutionPlan;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Prints a plan on the official PSHS-00-F-HRU-34 form (A4 landscape) with its e-signatures and verify footer. */
class WorkSubstitutionPlanPdfService
{
    public const FORM_CODE = 'PSHS-00-F-HRU-34-Ver02-Rev0-05/08/26';

    public function __construct(
        private readonly WorkSubstitutionPlanService $plans,
        private readonly DigitalSignatureService $signatures,
        private readonly PersonNameFormatter $names,
    ) {}

    public function render(WorkSubstitutionPlan $plan): string
    {
        $plan->load(['teacher', 'approver', 'periods.substitute']);
        $sigs = $this->plans->signaturesFor($plan);
        $footer = $this->signatures->documentFooter(WorkSubstitutionPlan::class, $plan->id);

        $html = view('work-substitution.plan-pdf', [
            'plan' => $plan,
            'teacherName' => mb_strtoupper($this->names->formal($plan->teacher)),
            'approverName' => $plan->approver ? mb_strtoupper($this->names->formal($plan->approver)) : '',
            'substituteNames' => $plan->periods->pluck('substitute')->unique('id')->mapWithKeys(fn ($u) => [$u->id => mb_convert_case($this->names->formal($u), MB_CASE_TITLE)]),
            'sigs' => $sigs,
            'footer' => $footer,
            'formCode' => self::FORM_CODE,
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 12,
            'margin_bottom' => 16,
            'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle("Work Substitution Plan #{$plan->id}");
        $mpdf->SetHTMLFooter('<div style="font-size:7pt;color:#444;font-family:Arial;">'.self::FORM_CODE.'</div>');

        // Base64 signature images can exceed PHP's default pcre.backtrack_limit.
        $prev = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', (string) (10 * 1000 * 1000));
        $mpdf->WriteHTML($html);
        ini_set('pcre.backtrack_limit', (string) $prev);

        return $mpdf->Output('', 'S');
    }

    public function stream(WorkSubstitutionPlan $plan): StreamedResponse
    {
        $bytes = $this->render($plan);

        return new StreamedResponse(function () use ($bytes) {
            echo $bytes;
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Work-Substitution-Plan-'.$plan->id.'.pdf"',
            'Content-Length' => strlen($bytes),
        ]);
    }
}
