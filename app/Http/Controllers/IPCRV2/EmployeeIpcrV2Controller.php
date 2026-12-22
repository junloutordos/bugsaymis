<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Models\IPCRRatingPeriod;
use App\Models\IPCRV2\IpcrV2CoreItem;
use App\Models\IPCRV2\IpcrV2Record;
use App\Models\IPCRV2\IpcrV2SupportItem;
use App\Services\DigitalSignatureService;
use App\Services\IPCRV2\IpcrV2GenerationService;
use App\Services\IPCRV2\IpcrV2WorkflowService;
use App\Services\IPCRV2\Rating\RaterAssignment;
use App\Services\IPCRV2\Rating\RowScoring;
use App\Services\IPCRV2\StrategicFunctionService;
use App\Services\PersonNameFormatter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class EmployeeIpcrV2Controller extends Controller
{
    private const EDITABLE_STATUSES = [
        IpcrV2WorkflowService::STATUS_NEW_TARGET,
        IpcrV2WorkflowService::STATUS_RETURNED,
    ];

    public function __construct(
        private IpcrV2WorkflowService $workflow,
        private IpcrV2GenerationService $generation,
        private StrategicFunctionService $strategic,
        private \App\Services\PerformanceManagement\IPCRWorkflowService $v1Chain,
        private \App\Services\IPCRV2\IpcrV2SummaryService $summaryService,
        private DigitalSignatureService $sigService = new DigitalSignatureService(),
        private PersonNameFormatter $nameFormatter = new PersonNameFormatter()
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $records = IpcrV2Record::where('user_id', $user->id)
            ->with([
                'period',
                'coreItems:id,ipcr_v2_id,target,actual_accomplishment',
                'supportItems:id,ipcr_v2_id,target,actual_accomplishment',
                'statusLogs.actor:id,name',
            ])
            ->latest('id')
            ->get();

        $pending = \App\Models\EmployeeFunctionRequest::pending()
            ->whereIn('ipcr_v2_id', $records->pluck('id'))
            ->pluck('ipcr_v2_id')
            ->countBy();

        foreach ($records as $record) {
            // The core item's computed student-evaluation row is not needed for a progress count.
            $record->coreItems->each->setAppends([]);
            $record->setAttribute('pending_requests_count', $pending->get($record->id, 0));
        }

        $periods = IPCRRatingPeriod::open()->get();

        return Inertia::render('IPCRV2/EmployeeIpcrV2Index', [
            'records' => $records,
            'openPeriods' => $periods->map(fn (IPCRRatingPeriod $p) => [
                ...$p->only('id', 'label', 'year', 'semester', 'is_current'),
                'start_date' => $p->start_date?->format('Y-m-d'),
                'end_date' => $p->end_date?->format('Y-m-d'),
                'hr_deadline' => $p->hrDeadline(),
            ])->values(),
            'readiness' => (object) $periods
                ->reject(fn ($p) => $records->contains('rating_period_id', $p->id))
                ->mapWithKeys(fn ($p) => [$p->id => $this->generation->readiness($user, $p)])
                ->all(),
            'supervisorName' => ($supervisor = $this->supervisorFor($user)) ? $this->nameFormatter->formal($supervisor) : null,
        ]);
    }

    /** Who reviews this employee's IPCR: the immediate supervisor, or the Campus Director for a Division Chief. */
    private function supervisorFor(\App\Models\User $user): ?\App\Models\User
    {
        return $this->v1Chain->immediateSupervisorFor($user)
            ?? ($user->hasRole('DivisionChief') ? \App\Models\User::havingRole('OCD')->first() : null);
    }

    public function show(Request $request, int $id)
    {
        $record = IpcrV2Record::with(['user.pds.personalInfo', 'coreItems', 'supportItems', 'period', 'statusLogs.actor'])->findOrFail($id);

        $isOwner = $record->user_id === $request->user()->id;
        abort_unless(
            $isOwner || $this->workflow->canManage($request->user(), $record),
            403,
            "You are not this employee's immediate supervisor and cannot view this IPCR V2."
        );

        $record->user->setAttribute('formatted_name', $this->nameFormatter->formal($record->user));
        $this->markPlanColumnsOff($record);

        $supervisor = $this->supervisorFor($record->user);
        $ocdUser = \App\Models\User::havingRole('OCD')->first();

        return Inertia::render('IPCRV2/EmployeeIpcrV2Show', [
            // First: it marks the not-applicable columns the other props print.
            'rowRaters' => app(\App\Services\IPCRV2\Rating\RowRaterView::class)->for($record, $request->user()),
            'entriesLocked' => $record->entriesLocked(),
            'evidence' => app(\App\Services\IPCRV2\IpcrV2EvidenceService::class)->forRecord($record),
            'ipcr' => $record,
            'strategicIndicators' => $this->strategic->currentIndicators($record->period),
            'supervisor' => $supervisor ? [...$supervisor->only('name', 'position'), 'formatted_name' => $this->nameFormatter->formal($supervisor)] : null,
            'ocdUser' => $ocdUser ? [...$ocdUser->only('name', 'position'), 'formatted_name' => $this->nameFormatter->formal($ocdUser)] : null,
            'summary' => $this->summaryService->buildRows($record),
            'isOwner' => $isOwner,
            'isMutable' => $record->isMutable(),
            ...$this->functionRequestProps($record, $isOwner),
            'hasPin' => ! empty($request->user()->signature_pin),
            'signatureUri' => $this->sigService->getSignatureDataUri($request->user()),
        ]);
    }

    public function generateTargets(Request $request)
    {
        $data = $request->validate(['rating_period_id' => 'required|exists:ipcr_rating_periods,id']);
        $period = IPCRRatingPeriod::findOrFail($data['rating_period_id']);

        $record = $this->generation->generateTargets($request->user(), $period);

        return redirect()->route('employee-ipcr-v2.show', $record->id)->with('success', 'IPCR V2 targets generated.');
    }

    public function syncFunctions(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertOwner($request->user(), $record);
        $this->workflow->assertMutable($record);
        $this->assertEntriesOpen($record);

        $added = $this->generation->syncNewFunctions($record);

        return back()->with('success', $added > 0
            ? "Synced {$added} new function(s) from Employee Functions."
            : 'No new functions to sync.');
    }

    public function submitForReview(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertOwner($request->user(), $record);

        $record->loadMissing('coreItems', 'supportItems');
        $missing = $record->coreItems->concat($record->supportItems)
            ->filter(fn ($item) => ! filled($item->target))
            ->count();

        if ($missing > 0) {
            throw ValidationException::withMessages([
                'target' => "{$missing} Core/Support item(s) still need a target before you can submit for review.",
            ]);
        }

        $data = $request->validate(['pin' => 'nullable|string']);
        $this->sigService->assertSigningPin($request->user(), $data['pin'] ?? null);

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_FOR_REVIEW,
            actor: $request->user(),
            actionType: 'submitted',
            signedViaPin: ! empty($request->user()->signature_pin),
        );

        return back()->with('success', 'Submitted for review.');
    }

    /** Tells the self-rating form which columns the work plan switches off. For display only. */
    private function markPlanColumnsOff(IpcrV2Record $record): void
    {
        if (! app(RaterAssignment::class)->appliesTo($record)) {
            return;
        }
        $scoring = app(RowScoring::class);
        foreach ($record->coreItems->concat($record->supportItems) as $item) {
            $item->setAttribute('self_off', array_values($item->plan_na_columns ?? $scoring->planOff($item)));
        }
    }

    public function submitForRating(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertOwner($request->user(), $record);

        $record->loadMissing('coreItems', 'supportItems');
        if (app(RaterAssignment::class)->appliesTo($record)) {
            // Columns that are not applicable must not hold the submission up.
            $scoring = app(RowScoring::class);
            // In memory only: nothing is saved unless the submission goes through (RaterAssignment stores it).
            foreach ($record->coreItems->concat($record->supportItems) as $item) {
                $item->self_row_average = $scoring->average($item, 'self_');
            }
        }
        $missing = $record->coreItems->whereNull('self_row_average')->count()
            + $record->supportItems->whereNull('self_row_average')->count();

        if ($missing > 0) {
            throw ValidationException::withMessages([
                'self_rating' => "{$missing} Core/Support item(s) still need a self-rating before you can submit for rating.",
            ]);
        }

        $data = $request->validate(['pin' => 'nullable|string']);
        $this->sigService->assertSigningPin($request->user(), $data['pin'] ?? null);

        $this->workflow->transition(
            $record,
            IpcrV2WorkflowService::STATUS_FOR_RATING,
            extra: ['submitted_for_rating_at' => now()],
            actor: $request->user(),
            actionType: 'submitted',
            signedViaPin: ! empty($request->user()->signature_pin),
        );

        return back()->with('success', 'Submitted for rating.');
    }

    public function updateCoreItem(Request $request, int $id, IpcrV2CoreItem $coreItem)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertOwner($request->user(), $record);
        $this->workflow->assertMutable($record);
        abort_if($coreItem->ipcr_v2_id !== $record->id, 404);
        $this->assertEntriesOpen($record);

        if (in_array($record->status, self::EDITABLE_STATUSES, true)) {
            $data = $request->validate(['target' => 'nullable|string|max:1000']);
            $coreItem->fill($data)->save();

            return back();
        }

        if ($coreItem->success_indicator !== null) {
            $data = $request->validate([
                'actual_accomplishment' => 'nullable|string|max:1000',
                'mov_link' => 'nullable|string|max:500',
                'self_quality_rating' => 'nullable|integer|min:1|max:5',
                'self_efficiency_rating' => 'nullable|integer|min:1|max:5',
                'self_timeliness_rating' => 'nullable|integer|min:1|max:5',
            ]);
        } else {
            $data = $request->validate([
                'actual_accomplishment' => 'nullable|string|max:1000',
                'mov_link' => 'nullable|string|max:500',
                'self_student_feedback_rating' => 'nullable|integer|min:1|max:5',
                'self_supervisor_feedback_rating' => 'nullable|integer|min:1|max:5',
                'self_im_development_rating' => 'nullable|integer|min:1|max:5',
                'self_timeliness_rating' => 'nullable|integer|min:1|max:5',
            ]);
        }

        $coreItem->fill($data);

        if ($coreItem->success_indicator !== null) {
            $ratings = [$coreItem->self_quality_rating, $coreItem->self_efficiency_rating, $coreItem->self_timeliness_rating];
            $coreItem->self_row_average = in_array(null, $ratings, true) ? null : round(array_sum($ratings) / 3, 2);
        } else {
            $ratings = [
                $coreItem->self_student_feedback_rating, $coreItem->self_supervisor_feedback_rating,
                $coreItem->self_im_development_rating, $coreItem->self_timeliness_rating,
            ];
            $coreItem->self_row_average = in_array(null, $ratings, true)
                ? null
                : round($ratings[0] * 0.30 + $ratings[1] * 0.20 + $ratings[2] * 0.20 + $ratings[3] * 0.30, 2);
        }

        if (app(RaterAssignment::class)->appliesTo($record)) {
            $coreItem->self_row_average = app(RowScoring::class)->average($coreItem, 'self_');
        }
        $coreItem->save();

        return back()->with('success', 'Updated.');
    }

    public function updateSupportItem(Request $request, int $id, IpcrV2SupportItem $supportItem)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertOwner($request->user(), $record);
        $this->workflow->assertMutable($record);
        abort_if($supportItem->ipcr_v2_id !== $record->id, 404);
        $this->assertEntriesOpen($record);

        if (in_array($record->status, self::EDITABLE_STATUSES, true)) {
            $data = $request->validate(['target' => 'nullable|string|max:1000']);
            $supportItem->fill($data)->save();

            return back();
        }

        $data = $request->validate([
            'actual_accomplishment' => 'nullable|string|max:1000',
            'mov_link' => 'nullable|string|max:500',
            'self_quality_rating' => 'nullable|integer|min:1|max:5',
            'self_efficiency_rating' => 'nullable|integer|min:1|max:5',
            'self_timeliness_rating' => 'nullable|integer|min:1|max:5',
        ]);

        $supportItem->fill($data);

        $ratings = [$supportItem->self_quality_rating, $supportItem->self_efficiency_rating, $supportItem->self_timeliness_rating];
        $supportItem->self_row_average = in_array(null, $ratings, true) ? null : round(array_sum($ratings) / 3, 2);

        if (app(RaterAssignment::class)->appliesTo($record)) {
            $supportItem->self_row_average = app(RowScoring::class)->average($supportItem, 'self_');
        }
        $supportItem->save();

        return back()->with('success', 'Updated.');
    }

    /** Once row raters are scoring, what they are scoring cannot change underneath them. */
    private function assertEntriesOpen(IpcrV2Record $record): void
    {
        abort_if($record->entriesLocked(), 403, 'This IPCR has been submitted for rating, so your entries are locked.');
    }

    public function destroy(Request $request, int $id)
    {
        $record = IpcrV2Record::findOrFail($id);
        $this->workflow->assertOwner($request->user(), $record);
        $this->workflow->assertMutable($record);
        abort_unless(
            in_array($record->status, self::EDITABLE_STATUSES, true),
            403,
            'Only IPCR V2 records that are new or returned for revision can be deleted.'
        );

        $record->delete();

        return back()->with('success', 'IPCR V2 record deleted.');
    }

    /** What the employee needs to ask for a function to be added or removed, and what they already asked. */
    private function functionRequestProps(IpcrV2Record $record, bool $isOwner): array
    {
        if (! $isOwner) {
            return ['functionRequests' => [], 'functionRequestMeta' => ['canRequest' => false, 'approverName' => null, 'lockedFunctions' => (object) []]];
        }

        $service = app(\App\Services\EmployeeFunctionRequestService::class);
        $requests = \App\Models\EmployeeFunctionRequest::with('decider:id,name')->where('ipcr_v2_id', $record->id)->latest('id')->get();
        $plans = \App\Models\WorkDistributionPlan::whereIn('id', $requests->flatMap(fn ($r) => $r->work_distribution_plan_ids ?? [])->unique()->all())
            ->pluck('success_indicator', 'id');

        return [
            'functionRequests' => $requests->map(fn ($r) => [
                'id' => $r->id, 'action' => $r->action, 'label' => $r->label, 'function_type' => $r->function_type, 'employee_function_id' => $r->employee_function_id,
                'status' => $r->status, 'reason' => $r->reason, 'decision_note' => $r->decision_note,
                'decided_by_name' => $r->decider?->name, 'decided_at' => $r->decided_at?->toISOString(), 'created_at' => $r->created_at?->toISOString(),
                'plans' => collect($r->approved_plan_ids ?? $r->work_distribution_plan_ids ?? [])->map(fn ($pid) => ['id' => $pid, 'success_indicator' => $plans[$pid] ?? null])->values()->all(),
            ])->values()->all(),
            'functionRequestMeta' => [
                'canRequest' => $record->targetsEditable(),
                'approverName' => $service->approverFor($record->user)?->name,
                'lockedFunctions' => (object) \App\Models\EmployeeFunction::where('user_id', $record->user_id)->whereNotNull('sync_source_key')->get()
                    ->mapWithKeys(fn ($f) => [$f->id => $service->lockReason($f)])->filter()->all(),
            ],
        ];
    }
}
