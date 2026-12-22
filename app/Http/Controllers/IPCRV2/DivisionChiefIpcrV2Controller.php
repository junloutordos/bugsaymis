<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Services\DigitalSignatureService;
use App\Services\IPCRV2\IpcrV2StudentEvalService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\IPCRV2\StrategicFunctionService;
use App\Services\PersonNameFormatter;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DivisionChiefIpcrV2Controller extends Controller
{
    public function __construct(
        private IpcrV2WorkflowService $workflow,
        private StrategicFunctionService $strategic,
        private \App\Services\IPCRV2\IpcrV2SummaryService $summaryService = new \App\Services\IPCRV2\IpcrV2SummaryService(),
        private DigitalSignatureService $sigService = new DigitalSignatureService(),
        private PersonNameFormatter $nameFormatter = new PersonNameFormatter(),
        private \App\Services\PerformanceManagement\CommitteeIpcrRatingService $committeeRating = new \App\Services\PerformanceManagement\CommitteeIpcrRatingService(),
    ) {}

    public function index(Request $request)
    {
        $records = IpcrV2Record::with('user.pds.personalInfo', 'period')
            ->whereHas('user', function ($q) use ($request) {
                $q->where('division_id', $request->user()->division_id);
            })
            ->latest('id')
            ->get();
        $records->each(fn ($record) => $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user)));

        return Inertia::render('IPCRV2/DivisionChiefIpcrV2Index', ['records' => $records]);
    }

    public function show(Request $request, int $id)
    {
        $record = IpcrV2Record::with(['user.pds.personalInfo', 'coreItems', 'supportItems', 'period', 'coachingSessions', 'statusLogs.actor'])->findOrFail($id);

        abort_unless(
            $request->user()->hasRole('OCD') || $record->user?->division_id === $request->user()->division_id,
            403,
            'This employee is not in your division.'
        );

        $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user));
        $ocdUser = \App\Models\User::havingRole('OCD')->first();

        $record->supportItems->each(
            fn ($item) => $item->setAttribute('is_committee_sourced', $this->committeeRating->isCommitteeSourced($item))
        );

        return Inertia::render('IPCRV2/DivisionChiefIpcrV2Show', [
            // First: it marks the not-applicable columns the other props print.
            'rowRaters' => app(\App\Services\IPCRV2\Rating\RowRaterView::class)->for($record, $request->user()),
            'evidence' => app(\App\Services\IPCRV2\IpcrV2EvidenceService::class)->forRecord($record),
            'trail' => app(\App\Services\IPCRV2\IpcrV2TrailService::class)->forRecord($record, $request->user()),
            'ipcr' => $record,
            // Waiting add/remove-function requests the rater can decide right here (the Approvals inbox lists them too).
            'functionRequests' => app(\App\Services\EmployeeFunctionRequestService::class)->cardsFor($request->user(), $record),
            'strategicIndicators' => $this->strategic->currentIndicators($record->period),
            'ocdUser' => $ocdUser ? [...$ocdUser->only('name', 'position'), 'formatted_name' => $this->nameFormatter->formal($ocdUser)] : null,
            'summary' => $this->summaryService->buildRows($record),
            'isMutable' => $record->isMutable(),
            'hasPin' => ! empty($request->user()->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($request->user()),
            // Read-only Submission Rating evidence (SWR-2026-0009). Shown only to the employee's rater;
            // it never fills in or changes a rating.
            'submissionEvidence' => ($this->workflow->canManage($request->user(), $record) || $request->user()->isSuperAdmin())
                ? app(\App\Services\SubmissionRating\SubmissionRatingReportService::class)->evidenceForIpcr($record)
                : null,
        ]);
    }

    public function approveTargets(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanManage($request->user(), $record);

        $data = $request->validate(['pin' => 'nullable|string']);
        $this->sigService->assertSigningPin($request->user(), $data['pin'] ?? null);

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_TARGETS_APPROVED,
            extra: ['target_approved_at' => now()],
            actor: $request->user(),
            actionType: 'approved',
            signedViaPin: ! empty($request->user()->signature_pin),
        );

        return back()->with('success', 'Targets approved.');
    }

    public function disapproveTargets(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanManage($request->user(), $record);

        $data = $request->validate(['remarks' => 'required|string|max:1000']);

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_RETURNED,
            actor: $request->user(),
            remarks: $data['remarks'],
            actionType: 'returned',
        );

        return back()->with('success', 'Returned for revision.');
    }

    /**
     * The PMT returns an IPCR "to the Division Chief for revision" (status PMT Returned for Revision). The workflow's only
     * way out of that status is back to Targets Approved, so this is the Division Chief's action to take it. The status is
     * checked explicitly: Targets Approved is also reachable from For Review, which must still go through approveTargets
     * (with its signing PIN).
     */
    public function reopenAfterPmtReturn(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanEndorse($request->user(), $record);
        abort_unless($record->status === IpcrV2WorkflowService::STATUS_PMT_RETURNED, 403, 'Only an IPCR V2 returned by the PMT can be reopened for revision.');

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_TARGETS_APPROVED,
            actor: $request->user(),
            remarks: "Reopened by {$request->user()->name} for revision after the PMT returned it.",
            actionType: 'reopened',
        );

        return back()->with('success', 'Reopened for revision.');
    }

    public function rateCoreItem(Request $request, int $id, IpcrV2CoreItem $coreItem)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanManage($request->user(), $record);
        abort_if($coreItem->ipcr_v2_id !== $record->id, 404);
        abort_if($record->usesRowRaters(), 403, 'Each row of this IPCR is rated by its own rater, under Rows to Rate.');

        // A WDP-tagged materialized row (success_indicator set) is rated
        // Quality/Efficiency/Timeliness like a Support item; an untagged
        // (teaching-load) row keeps the fixed CSC 4-criteria rubric.
        // The by-Students row takes Q from the CID student evaluation; the Division Chief rates only E and T.
        $studentEval = app(IpcrV2StudentEvalService::class);
        if ($studentEval->isStudentEvalRow($coreItem)) {
            $data = $request->validate([
                'efficiency_rating' => 'required|integer|min:1|max:5',
                'timeliness_rating' => 'required|integer|min:1|max:5',
                'remarks' => 'nullable|string|max:1000',
            ]);
            $quality = $studentEval->resolve($coreItem);
            abort_if($quality === null, 422, 'The student evaluation result is not available yet.');
            $data['row_average'] = round(($quality + $data['efficiency_rating'] + $data['timeliness_rating']) / 3, 2);
            $coreItem->update($data);

            return back()->with('success', 'Rated.');
        }

        if ($coreItem->success_indicator !== null) {
            $data = $request->validate([
                'quality_rating' => 'required|integer|min:1|max:5',
                'efficiency_rating' => 'required|integer|min:1|max:5',
                'timeliness_rating' => 'required|integer|min:1|max:5',
                'remarks' => 'nullable|string|max:1000',
            ]);

            $data['row_average'] = round(($data['quality_rating'] + $data['efficiency_rating'] + $data['timeliness_rating']) / 3, 2);

            $coreItem->update($data);

            return back()->with('success', 'Rated.');
        }

        $data = $request->validate([
            'student_feedback_rating' => 'required|integer|min:1|max:5',
            'supervisor_feedback_rating' => 'required|integer|min:1|max:5',
            'im_development_rating' => 'required|integer|min:1|max:5',
            'timeliness_rating' => 'required|integer|min:1|max:5',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $data['row_average'] = round(
            $data['student_feedback_rating'] * 0.30
            + $data['supervisor_feedback_rating'] * 0.20
            + $data['im_development_rating'] * 0.20
            + $data['timeliness_rating'] * 0.30,
            2
        );

        $coreItem->update($data);

        return back()->with('success', 'Rated.');
    }

    public function rateSupportItem(Request $request, int $id, IpcrV2SupportItem $supportItem)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanManage($request->user(), $record);
        abort_if($supportItem->ipcr_v2_id !== $record->id, 404);
        abort_if($record->usesRowRaters(), 403, 'Each row of this IPCR is rated by its own rater, under Rows to Rate.');
        abort_if(
            $this->committeeRating->isCommitteeSourced($supportItem),
            403,
            'This item is rated via its Committee Assignment, not here.'
        );

        $data = $request->validate([
            'quality_rating' => 'required|integer|min:1|max:5',
            'efficiency_rating' => 'required|integer|min:1|max:5',
            'timeliness_rating' => 'required|integer|min:1|max:5',
            'remarks' => 'nullable|string|max:1000',
        ]);

        $data['row_average'] = round(($data['quality_rating'] + $data['efficiency_rating'] + $data['timeliness_rating']) / 3, 2);

        $supportItem->update($data);

        return back()->with('success', 'Rated.');
    }

    /**
     * Moves the record to PMT. A record still sitting in "Submitted for
     * Rating" has no explicit "mark as rated" action in the UI — this
     * bridges STATUS_FOR_RATING -> STATUS_RATED -> STATUS_SUBMITTED_PMT as
     * two audited transitions in one request, rather than adding a new
     * button/route/permission for a milestone with no independent meaning
     * to the Division Chief.
     */
    public function submitToPMT(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanEndorse($request->user(), $record);

        // The comments box is a separate "Save Comments" step; the page sends its current text with the submit so a
        // typed-but-unsaved comment is not lost (and still reaches the printed IPCR). Same rule as updateComments():
        // only the immediate supervisor / OCD may write it.
        if ($request->exists('comments_recommendations') && $this->workflow->canManage($request->user(), $record)) {
            $data = $request->validate(['comments_recommendations' => 'nullable|string|max:2000']);
            $this->workflow->assertMutable($record);
            $record->update($data);
        }

        if ($record->status === IpcrV2WorkflowService::STATUS_FOR_RATING) {
            $this->workflow->transition(
                $record,
                IpcrV2WorkflowService::STATUS_RATED,
                actor: $request->user(),
                actionType: 'rated',
            );
            $record = $record->fresh();
        }

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_SUBMITTED_PMT,
            extra: ['submitted_for_pmtreview_at' => now()],
            actor: $request->user(),
            actionType: 'submitted',
        );

        return back()->with('success', 'Submitted to PMT.');
    }

    public function updateComments(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertCanManage($request->user(), $record);
        $this->workflow->assertMutable($record);

        $data = $request->validate(['comments_recommendations' => 'nullable|string|max:2000']);
        $record->update($data);

        return back()->with('success', 'Comments saved.');
    }
}
