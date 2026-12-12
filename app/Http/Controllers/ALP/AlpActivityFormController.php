<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Services\ALP\AlpAccessService;
use App\Services\ALP\AlpActivityFormService;
use App\Services\ALP\AlpPdfService;
use App\Services\ALP\AlpReportSigningService;
use App\Services\StudentSignature\OfficerFormSigningService;
use Illuminate\Http\Request;

/** SWR-2026-0086 / 0087: the Activity Proposal (DSA-01) and Activity Report (DSA-06) of one activity. */
class AlpActivityFormController extends Controller
{
    public function __construct(
        private readonly AlpActivityFormService $forms,
        private readonly AlpAccessService $access,
        private readonly AlpReportSigningService $signing,
    ) {}

    /** The editor's data: the saved form, or what the activity plan already knows. */
    public function show(Request $request, AlpProgramCycle $cycle, AlpActivity $activity, string $kind)
    {
        $this->access->authorizeView($request->user(), $cycle);
        abort_unless($activity->alp_program_cycle_id === $cycle->id, 404);
        $type = AlpActivityFormService::typeFor($kind);
        $activity->setRelation('cycle', $cycle);

        return response()->json($this->forms->payload($activity, $type, $request->user()) + [
            'can_edit' => $this->access->canManage($request->user(), $cycle),
        ]);
    }

    /** Save as a draft, or submit it to its chain. */
    public function store(Request $request, AlpProgramCycle $cycle, AlpActivity $activity, string $kind)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($activity->alp_program_cycle_id === $cycle->id, 404);
        $type = AlpActivityFormService::typeFor($kind);
        $activity->setRelation('cycle', $cycle);
        $input = $request->validate(['status' => 'required|in:draft,submitted', 'data' => 'required|array']);

        [$report, $submitted] = $this->forms->save($activity, $type, $input['data'], $input['status'], $request->user());

        if ($submitted) {
            $next = $this->signing->nextStage($report->fresh())['stage'] ?? null;
            if ($next === 'president') {
                app(OfficerFormSigningService::class)->notifyTurn($report, 'president');
            } else {
                $this->signing->notifyNext($report, $request->user());
            }
        }

        return response()->json(
            $this->forms->payload($activity, $type, $request->user()) + ['can_edit' => true, 'message' => $submitted ? 'Sent for signing. The club President signs first.' : 'Draft saved.']
        );
    }

    /** One picture for the report's snapshots, sent as a base64 data URI in JSON (never multipart: Cloudflare blocks it). */
    public function photo(Request $request, AlpProgramCycle $cycle, AlpActivity $activity)
    {
        $this->access->authorizeManage($request->user(), $cycle);
        abort_unless($activity->alp_program_cycle_id === $cycle->id, 404);
        $data = $request->validate(['photo_base64' => 'required|string|max:9000000']);

        return response()->json(['file_id' => $this->forms->storePhoto($cycle, $data['photo_base64'])]);
    }

    /** Streams a stored snapshot to someone who may see the club. */
    public function photoFile(Request $request, AlpProgramCycle $cycle, string $fileId)
    {
        $this->access->authorizeView($request->user(), $cycle);
        $key = app(\App\Services\ALP\AlpFileService::class)->decode($fileId);
        abort_unless($key && str_starts_with($key, "ALP/{$cycle->school_year_id}/{$cycle->id}/activity-forms/"), 404);

        return app(\App\Services\ALP\AlpFileService::class)->stream($fileId);
    }

    /**
     * The PDF. Outside the ALP permission group on purpose: the CID Chief, Accountant, Budget Officer, FAD Chief and Campus Director
     * sign these without holding any ALP permission, so a signer of the form may open it too.
     */
    public function pdf(Request $request, AlpReport $report, AlpPdfService $pdf)
    {
        abort_unless($report->isActivityForm(), 404);
        $user = $request->user();
        $cycle = $report->cycle;
        abort_unless($this->access->canView($user, $cycle) || $this->isSigner($report, $user), 403);

        return response($pdf->report($report), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.AlpActivityFormService::FORMS[$report->report_type]['code'].'-'.($report->form_no ?? $report->id).'.pdf"',
        ]);
    }

    private function isSigner(AlpReport $report, $user): bool
    {
        return collect($this->signing->status($report))->contains(fn ($s) => (int) $s['user_id'] === (int) $user->id)
            || $this->signing->canSign($report, $user);
    }
}
