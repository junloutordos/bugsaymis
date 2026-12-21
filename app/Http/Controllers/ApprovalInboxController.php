<?php

namespace App\Http\Controllers;

use App\Services\Delegation\ActingFor;
use App\Services\Delegation\ApprovalAuthority;
use App\Http\Controllers\ClassRecord\ClassRecordAssessmentController;
use App\Http\Controllers\ComputerLabScheduleApprovalController;
use App\Http\Controllers\FacultyLoading\ClassScheduleApprovalController;
use App\Http\Controllers\HR\LeaveApplicationController;
use App\Http\Controllers\HumanResource\GatePassController;
use App\Models\ClassRecord\ClassRecordAssessmentDeletionRequest;
use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\Administration\CoaVisit;
use App\Models\ComputerLabScheduleApproval;
use App\Models\Division;
use App\Models\FacilityRequest;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\ClassScheduleApprovalBatch;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\HR\HrDocumentRequest;
use App\Models\HR\LeaveApplication;
use App\Models\ITJobRequest;
use App\Models\MessengerialRequest;
use App\Models\PMS;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use App\Services\ApprovalInboxService;
use App\Services\HR\OcdCancellationScope;
use App\Services\CoaRequestService;
use App\Services\DigitalSignatureService;
use App\Services\HR\HrDocumentRequestService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ApprovalInboxController extends Controller
{
    private const VALID_TYPES = [
        'it_job_requests',
        'vehicle_requests',
        'facility_requests',
        'work_requests',
        'service_requests',
        'messengerial_requests',
        'gate_passes',
        'leave_applications',
        'pms_schedules',
        'class_schedules',
        'computer_lab_schedules',
        'assessment_deletion_requests',
        'employee_function_requests',
        'class_record_quarters',
        'class_record_unlock_requests',
        'wat_reviews',
        'ila_compliance_summaries',
        'ila_monitoring_reports',
        'submission_rating_reports',
        'work_substitution_plans',
        'hr_document_requests',
        'coa_requests',
        'scm_packet_signatures',
        'alp_cycles',
        'alp_activities',
        'alp_reports',
        'alp_certificates',
        'alp_anecdotals',
        'rh_housekeeping_batches',
    ];

    /**
     * Cancellation requests are decided through the leave / gate pass modules' own cancellation logic (credit
     * restore, substitution revoke, DTR recompute), so they sit outside VALID_TYPES — which also keeps them
     * out of bulk approve.
     */
    private const CANCELLATION_TYPES = ['leave_cancellations', 'gate_pass_cancellations', 'leave_recalls'];

    /**
     * GET /approvals
     */
    public function index(Request $request)
    {
        $user = $request->user();

        if (! $this->isApprover($user)) {
            abort(403, 'You do not have an approver role.');
        }

        $service = new ApprovalInboxService($user);
        $tabs = $service->getPendingItems();

        $totalCount = array_sum(array_column($tabs, 'count'));

        $filters = [
            'search' => $request->query('search', ''),
        ];

        $sigService = app(DigitalSignatureService::class);
        $hasPin = ! empty($user->signature_pin);
        $signatureUri = $sigService->getSignatureDataUri($user);

        $canPrintAllStages = $user->isSuperAdmin();

        // ?tab=<type> (the sign-in reminder's row links) opens the inbox on that tab, only if it is one of this user's.
        $initialTab = in_array($request->query('tab'), array_column($tabs, 'type'), true) ? $request->query('tab') : null;

        return Inertia::render('Approvals/Inbox', compact('tabs', 'totalCount', 'filters', 'hasPin', 'signatureUri', 'canPrintAllStages', 'initialTab'));
    }

    /** POST /inbox/reminder/seen: the sign-in reminder modal is on screen, so it is not shown again today. */
    public function reminderSeen(Request $request)
    {
        app(\App\Services\ApprovalReminderService::class)->markShown($request->user());

        return response()->noContent();
    }

    /**
     * GET /inbox/print[?type=vehicle_requests][&scope=all]
     *
     * Printable list of what is pending for the current user at their own approval stage(s) — all tabs,
     * or a single tab when ?type= is given. `scope=all` (Administrators only) prints every stage of every
     * module, like the Administrator's inbox; anyone else asking for it gets their own stage as usual.
     */
    public function print(Request $request)
    {
        $user = $request->user();

        if (! $this->isApprover($user)) {
            abort(403, 'You do not have an approver role.');
        }

        $type = $request->query('type');
        if ($type !== null && ! in_array($type, self::VALID_TYPES, true)) {
            abort(404, 'Invalid request type.');
        }

        $allStages = $request->query('scope') === 'all' && $user->isSuperAdmin();

        $tabs = collect((new ApprovalInboxService($user, personal: ! $allStages))->getPendingItems())
            ->when($type, fn ($c) => $c->where('type', $type))
            ->map(function ($tab) {
                $tab['items'] = array_map(fn ($item) => collect($item)->except('sections')->all(), $tab['items']);

                return $tab;
            })
            ->values()
            ->all();

        $titles = ['OCD' => 'Campus Director', 'DivisionChief' => 'Division Chief', 'FAD Chief' => 'FAD Chief', 'GSU Head' => 'GSU Head', 'CID Chief' => 'CID Chief'];
        $held = $user->roles->pluck('name')->filter(fn ($n) => isset($titles[$n]))->map(fn ($n) => $titles[$n])->values()->all();

        return Inertia::render('Approvals/InboxPrint', [
            'tabs'       => $tabs,
            'totalCount' => array_sum(array_column($tabs, 'count')),
            'activeType' => $type,
            'allStages'  => $allStages,
            'stageLabel' => $allStages ? null : ($held ? implode(', ', $held) : null),
            'printedBy'  => ['name' => $user->name, 'position' => $user->position],
            'printedAt'  => now()->toISOString(),
        ]);
    }

    /**
     * POST /approvals/{type}/{id}/approve
     */
    public function approve(Request $request, string $type, int $id)
    {
        if (in_array($type, self::CANCELLATION_TYPES, true)) {
            return $this->decideCancellationRequest($request, $type, $id, 'approve');
        }

        if (! in_array($type, self::VALID_TYPES, true)) {
            abort(404, 'Invalid request type.');
        }

        $user = $request->user();

        try {
            [$model, $record] = $this->resolveRecord($type, $id);

            $this->authoriseApproveOrDelegated($request, $type, $record);
            $this->checkPending($type, $record);

            return $this->recordIfDelegated($request, 'approved', $type, $record, $this->delegateApprove($request, $type, $record));
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (HttpException $e) {
            throw $e;
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            logger()->error('ApprovalInboxController::approve error', [
                'type' => $type,
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => 'An unexpected error occurred.'], 500);
        }
    }

    /**
     * Division Chief approve/decline of a gate pass through GatePassController::update(). update() refuses
     * with a JSON 4xx, or quietly ignores a status change it does not allow (e.g. the chief's own pass), and
     * the inbox used to flash "approved" regardless (ERR-2026-0201). Report the real outcome instead.
     */
    private function gatePassDivisionChiefDecision(Request $request, int $id, string $expectedStatus, string $doneMessage)
    {
        $verb = $expectedStatus === 'Approved' ? 'approved' : 'declined';
        $fallback = "This gate pass could not be {$verb}. It may no longer be pending, or it is your own gate pass, which you cannot act on.";

        try {
            $response = app(GatePassController::class)->update($request, $id);
        } catch (HttpException $e) {
            return back()->withErrors(['message' => $e->getMessage() ?: $fallback]);
        }

        if ($response instanceof \Illuminate\Http\JsonResponse && $response->getStatusCode() >= 400) {
            $data = $response->getData(true);
            $detail = collect($data['errors'] ?? [])->flatten()->first();

            return back()->withErrors(['message' => $detail ?: ($data['message'] ?? $fallback)]);
        }

        if (DB::table('gatepass')->where('id', $id)->value('status') !== $expectedStatus) {
            return back()->withErrors(['message' => $fallback]);
        }

        return back()->with('success', $doneMessage);
    }

    /**
     * POST /approvals/{type}/{id}/decline
     */
    public function decline(Request $request, string $type, int $id)
    {
        if (in_array($type, self::CANCELLATION_TYPES, true)) {
            return $this->decideCancellationRequest($request, $type, $id, 'reject');
        }

        if (! in_array($type, self::VALID_TYPES, true)) {
            abort(404, 'Invalid request type.');
        }

        $request->validate(['reason' => 'required|string|min:1|max:1000']);

        $user = $request->user();

        try {
            [$model, $record] = $this->resolveRecord($type, $id);

            $this->authoriseApproveOrDelegated($request, $type, $record);
            $this->checkPending($type, $record);

            return $this->recordIfDelegated($request, 'declined', $type, $record, $this->delegateDecline($request, $type, $record));
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (HttpException $e) {
            throw $e;
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            logger()->error('ApprovalInboxController::decline error', [
                'type' => $type,
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => 'An unexpected error occurred.'], 500);
        }
    }

    /**
     * GET /inbox/class-record-approvals/{approval}/detail — the quarter stats and signer timeline the
     * inbox drawer shows, loaded when an item is opened rather than for every item in the list.
     */
    public function classRecordDetail(Request $request, ClassRecordQuarterApproval $approval)
    {
        $user = $request->user();
        $svc = app(\App\Services\ClassRecord\QuarterApprovalService::class);
        abort_unless(
            $user->isSuperAdmin()
                || $user->hasRole('CID Chief')
                || in_array((int) $user->id, [(int) $approval->auh_user_id, (int) $approval->acidaa_user_id], true)
                || $svc->actingStage($approval, $user) !== null,
            403,
        );

        $record = $approval->classRecord;

        return response()->json([
            'stats' => $svc->quarterStats($record, $approval->quarter),
            'timeline' => $svc->timelineFor($approval),
            'status_label' => match ($approval->status) {
                ClassRecordQuarterApproval::STATUS_AWAITING_AUH => 'Awaiting '.app(\App\Services\ClassRecord\ClassRecordSignoffService::class)->auhPosition($record),
                ClassRecordQuarterApproval::STATUS_AWAITING_ACIDAA => 'Awaiting Assistant CID Chief for Academic Affairs',
                ClassRecordQuarterApproval::STATUS_AWAITING_CID => 'Awaiting CID Chief',
                default => ucfirst(str_replace('_', ' ', $approval->status)),
            },
        ]);
    }

    /**
     * GET /inbox/wat-reviews/{review}/detail — the signature stepper, coordinator thread and week
     * totals the inbox drawer shows, loaded when an item is opened rather than for every card.
     */
    public function watDetail(Request $request, \App\Models\ClassRecord\WatReview $review)
    {
        $user = $request->user();
        $svc = app(\App\Services\ClassRecord\WatReviewService::class);
        abort_unless(
            $user->isSuperAdmin() || $user->hasRole('CID Chief') || $svc->actingStage($review, $user) !== null
                || in_array((int) $user->id, [(int) $review->coordinator_user_id, (int) $review->acidaa_user_id], true),
            403,
        );

        $week = \App\Services\ClassRecord\WatRuleService::weekData($review->section_id, $review->school_year_id, $review->week_start->toDateString());
        $breakdown = \App\Services\ClassRecord\WatRuleService::teacherBreakdown($review->section_id, $review->school_year_id, $review->week_start->toDateString(), $week);
        $teachers = collect($breakdown['teachers']);

        return response()->json([
            'timeline' => $svc->timeline($review),
            'comments' => $review->comments()->with('author:id,name')->get()->map(fn ($c) => [
                'id' => $c->id, 'kind' => $c->kind, 'cycle' => $c->cycle, 'body' => $c->body,
                'author' => $c->author?->name, 'at' => $c->created_at?->toISOString(),
            ])->values(),
            'status_label' => match ($review->status) {
                \App\Models\ClassRecord\WatReview::STATUS_COORDINATOR_REVIEWED => 'Awaiting ACIDAA review',
                \App\Models\ClassRecord\WatReview::STATUS_ACIDAA_REVIEWED => 'Awaiting CID Chief approval',
                default => \App\Services\ClassRecord\WatReviewService::statusLabel($review->status),
            },
            'wat_stats' => [
                'graded' => $week['totals']['graded'],
                'major' => $week['totals']['major'],
                'graded_limit' => \App\Services\ClassRecord\WatRuleService::WEEKLY_GRADED_MAX,
                'major_limit' => \App\Services\ClassRecord\WatRuleService::WEEKLY_MAJOR_MAX,
                'over_weekly' => (bool) $week['totals']['over_weekly'],
                'over_daily' => collect($week['days'])->contains('over_daily', true),
                'teachers_total' => $teachers->count(),
                'teachers_plotted' => $teachers->where('plotted', true)->count(),
                'teachers_missing' => $teachers->where('status', 'not_plotted')->pluck('teacher_name')->values(),
            ],
            // Revision of a WAT regenerated after accepted reschedules: exactly what moved, so the approver reviews the diff.
            'revision_no' => (int) $review->revision_no,
            'revision_changes' => app(\App\Services\ClassRecord\WatRescheduleService::class)->revisionChanges($review),
            // The plotted content must still be what the coordinator signed; if not, only a return is possible.
            'content_changed' => (bool) ($review->content_hash
                && ! hash_equals($review->content_hash, $svc->contentHash($review->section_id, $review->school_year_id, $review->week_start->toDateString()))),
        ]);
    }

    /**
     * POST /inbox/wat-reviews/bulk-approve — one PIN signs many section-weeks (each with its own
     * signature). Items the user may not act on, or that went stale, are skipped and reported.
     */
    public function watBulkApprove(Request $request)
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer',
            'pin' => 'nullable|string',
        ]);

        $result = app(\App\Services\ClassRecord\WatReviewService::class)
            ->bulkApprove($validated['ids'], $request->user(), $validated['pin'] ?? null);

        return response()->json($result);
    }

    /**
     * POST /inbox/bulk-approve — one PIN approves many items of ONE type. Each item still runs the full
     * single-approve pipeline (resolve → authorise → pending-check → the module's own approve), so a
     * stale item or one the user has no authority over at its stage is skipped and reported, never
     * blocks the rest. The PIN is verified once up front so a typo costs one lockout attempt, not fifty.
     */
    public function bulkApprove(Request $request)
    {
        $validated = $request->validate([
            // A function request is decided one at a time: the approver may change its plans first.
            'type' => 'required|string|in:'.implode(',', self::VALID_TYPES).'|not_in:employee_function_requests',
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'integer',
            'pin' => 'nullable|string',
            // The version of each leave application the approver saw, keyed by id.
            'revisions' => 'nullable|array',
            'revisions.*' => 'integer',
        ]);

        $user = $request->user();
        abort_unless($this->isApprover($user), 403, 'You do not have an approver role.');
        app(DigitalSignatureService::class)->assertSigningPin($user, $validated['pin'] ?? null);

        $session = $request->session();
        $flashBefore = $session->get('_flash.new', []);
        $approved = [];
        $skipped = [];

        foreach (array_values(array_unique($validated['ids'])) as $id) {
            $session->forget(['errors', 'error']);
            try {
                // A fresh request per item: handlers merge() stage/action into theirs.
                $sub = Request::create($request->path(), 'POST', [
                    'pin' => $validated['pin'] ?? null,
                    'seen_revision' => $validated['revisions'][$id] ?? 0,
                ]);
                $sub->setUserResolver(fn () => $user);
                $sub->setLaravelSession($session);

                [, $record] = $this->resolveRecord($validated['type'], (int) $id);
                $this->authoriseApprove($user, $validated['type'], $record);
                $this->checkPending($validated['type'], $record);
                $response = $this->delegateApprove($sub, $validated['type'], $record);

                $failure = $this->bulkFailureMessage($response, $session);
                if ($failure !== null) {
                    $skipped[] = ['id' => (int) $id, 'reason' => $failure];
                } else {
                    $approved[] = (int) $id;
                }
            } catch (ValidationException $e) {
                // "stale": edited since the approver saw it, so the screen unticks it until it has been looked at again.
                $skipped[] = ['id' => (int) $id, 'reason' => collect($e->errors())->flatten()->first() ?: 'Could not be approved.']
                    + (isset($e->errors()['revision']) ? ['stale' => true] : []);
            } catch (HttpResponseException|HttpException $e) {
                $skipped[] = ['id' => (int) $id, 'reason' => ($e instanceof HttpException ? $e->getMessage() : '') ?: 'Could not be approved.'];
            } catch (\Throwable $e) {
                logger()->error('ApprovalInboxController::bulkApprove item failed', ['type' => $validated['type'], 'id' => $id, 'error' => $e->getMessage()]);
                $skipped[] = ['id' => (int) $id, 'reason' => 'An unexpected error occurred.'];
            }
        }

        // The handlers flash "success" for a redirect nobody follows — don't leave it for the next page load.
        $session->forget(array_diff($session->get('_flash.new', []), $flashBefore));
        $session->put('_flash.new', $flashBefore);
        $session->forget(['errors', 'error']);

        return response()->json(compact('approved', 'skipped'));
    }

    /** A delegated approve can "fail" without throwing: an error JSON, or a redirect carrying an error flash. */
    private function bulkFailureMessage($response, $session): ?string
    {
        if ($response instanceof \Illuminate\Http\JsonResponse && $response->getStatusCode() >= 400) {
            return $response->getData(true)['message'] ?? 'Could not be approved.';
        }
        if ($error = $session->get('error')) {
            return is_string($error) ? $error : 'Could not be approved.';
        }
        $bag = $session->get('errors');
        if ($bag && method_exists($bag, 'any') && $bag->any()) {
            return $bag->first() ?: 'Could not be approved.';
        }

        return null;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Approve / decline a leave or gate pass cancellation request from the inbox. The Division Chief of the
     * requester's division (or an Administrator) can approve or decline; HR holding the module's force-cancel
     * permission can only cancel it outright.
     */
    private function decideCancellationRequest(Request $request, string $type, int $id, string $decision)
    {
        $user = $request->user();

        if ($type === 'leave_recalls') {
            return $this->decideLeaveRecall($request, $id, $decision);
        }

        // Declining takes a reason; approving, or cancelling outright, takes remarks. Both need 10+ characters.
        $request->validate($decision === 'reject'
            ? ['reason' => 'required|string|min:10|max:1000']
            : ['remarks' => 'required|string|min:10|max:1000']);

        if ($type === 'leave_cancellations') {
            $record = LeaveApplication::with('user:id,division_id')->find($id);
            abort_unless($record, 404);

            $requesterId = $record->user_id;
            $requesterDivisionId = $record->user?->division_id;
            $canForce = $user->hasPermission('hr.leave.cancel.force');
        } else {
            $record = \App\Models\GatePass::find($id);
            abort_unless($record, 404);

            $requester = DB::table('users')->whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $record->badgeNumber])->first();
            $requesterId = $requester?->id;
            $requesterDivisionId = $requester?->division_id;
            $canForce = $user->hasPermission('hr.gatepass.cancel.force');
        }

        abort_unless($record->cancellation_status === 'pending', 409, 'This cancellation request has already been decided.');

        $isOwn = $requesterId !== null && (int) $requesterId === (int) $user->id;
        // The Head of Agency (OCD) has no Division Chief above her: HR (force-cancel holders) decides her leave cancellations.
        $isHeadOfAgencyLeave = $type === 'leave_cancellations' && $canForce && $record->user?->hasRole('OCD');
        // The Campus Director decides leave forwarded to him or approved, and gate passes that went through him.
        $isOcdScope = $type === 'leave_cancellations'
            ? OcdCancellationScope::decidesLeave($user, $record->status, (int) $requesterId)
            : OcdCancellationScope::decidesGatePass($user, $record->status, (string) $record->badgeNumber);
        $canDecide = ! $isOwn && ($user->isSuperAdmin()
            || $isHeadOfAgencyLeave
            || $isOcdScope
            || ($requesterDivisionId && Division::where('id', $requesterDivisionId)->where('division_chief_id', $user->id)->exists()));

        // A delegate covering the requester's Division Chief decides as themselves, with the chief's authority.
        if (! $canDecide && ! $isOwn && in_array($type, (array) config('delegation.honoured_types', []), true)) {
            $canDecide = $this->coveredChiefFor($request, $requesterId, $requesterDivisionId);
        }

        $leave = $type === 'leave_cancellations' ? app(LeaveApplicationController::class) : null;
        $gate = $type === 'gate_pass_cancellations' ? app(GatePassController::class) : null;

        if ($decision === 'reject') {
            abort_unless($canDecide, 403, 'Only the Division Chief or an Administrator can decline a cancellation request.');
            $request->merge(['action' => 'reject', 'remarks' => $request->input('reason')]);
            $leave ? $leave->decideCancellation($request, $record) : $gate->decideCancellationInApp($request, $record->id);

            return $this->recordIfDelegated($request, 'declined', $type, $record, back()->with('success', 'Cancellation request declined.'));
        }

        if ($canDecide) {
            $request->merge(['action' => 'approve']);
            $leave ? $leave->decideCancellation($request, $record) : $gate->decideCancellationInApp($request, $record->id);

            return $this->recordIfDelegated($request, 'approved', $type, $record, back()->with('success', 'Cancellation approved.'));
        }

        abort_unless($canForce && ! $isOwn, 403, 'You cannot decide this cancellation request.');
        $request->merge(['reason' => $request->input('remarks')]);
        $leave ? $leave->requestCancellation($request, $record) : $gate->requestCancellation($request, $record->id);

        return back()->with('success', 'Cancelled.');
    }

    /** A Division Chief's recall of approved leave: the Campus Director (or an Administrator) approves or declines it. */
    private function decideLeaveRecall(Request $request, int $id, string $decision)
    {
        $request->validate($decision === 'reject'
            ? ['reason' => 'required|string|min:10|max:1000']
            : ['remarks' => 'required|string|min:10|max:1000']);

        $recall = \App\Models\HR\LeaveRecall::findOrFail($id);

        return app(\App\Http\Controllers\HR\LeaveRecallController::class)->decideFor(
            $request->user(),
            $recall,
            $decision === 'reject' ? 'reject' : 'approve',
            (string) $request->input($decision === 'reject' ? 'reason' : 'remarks'),
        );
    }

    private function isApprover($user): bool
    {
        return $user->hasAnyRole(['Administrator', 'DivisionChief', 'GSU Head', 'OCD', 'FAD Chief'])
            || str_contains($user->position ?? '', 'FAD')
            || $user->hasPermission('hr.leave.approve')
            || $user->hasPermission('hr.leave.cancel.force')
            || $user->hasPermission('hr.gatepass.cancel.force')
            || Division::where('division_chief_id', $user->id)->exists()
            || $this->holdsAcidaaDesignation($user)
            || $this->holdsAcademicUnitHeadship($user)
            || $this->holdsClassRecordApproval($user)
            || $user->hasPermission('rh.housekeeping.review')   // SSD Chief: Good Housekeeping Checklist batches (SWR-2026-0057)
            || app(\App\Services\SCM\ScmSigningService::class)->isSignatory($user)
            || app(\App\Services\SCM\ScmSigningService::class)->isTeacherSigner($user)
            || \App\Models\WorkSubstitution\WorkSubstitutionPlan::where('status', 'submitted')
                ->where('approver_user_id', $user->id)->exists();
    }

    /** CID Chief, or the snapshotted AUH/ACIDAA of any open class-record quarter approval. */
    private function holdsClassRecordApproval($user): bool
    {
        return $user->hasRole('CID Chief')
            || ClassRecordQuarterApproval::open()
                ->where(fn ($q) => $q->where('auh_user_id', $user->id)->orWhere('acidaa_user_id', $user->id))
                ->exists()
            || \App\Models\ClassRecord\IlaMonitoringReport::awaitingApproval()
                ->where(fn ($q) => $q->whereIn('coordinator_user_id', $user->actingIds('ila'))->orWhere('acidaa_user_id', $user->id))
                ->exists();
    }

    /**
     * Whether $user is the current-school-year head of an active Academic
     * Unit. There is no dedicated "AUH" RBAC role — headship is derived from
     * academic_units.head_user_id, same source as
     * ApprovalInboxService::holdsAcademicUnitHeadship() and the shared
     * Inertia "isAUH" prop (HandleInertiaRequests). Must stay in sync with
     * both so the inbox route and its sidebar link agree on who is an
     * approver.
     */
    private function holdsAcademicUnitHeadship($user): bool
    {
        return AcademicUnit::where('head_user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))
            ->exists();
    }

    /**
     * Whether $user currently holds the ACIDAA (Assistant CID Chief for
     * Academic Affairs) load assignment for the current school year — same
     * lookup as ApprovalInboxService/ClassRecordAssessmentController.
     */
    private function holdsAcidaaDesignation($user): bool
    {
        $designationIds = Designation::whereIn('code', ['ACIDAA', 'SUP-ACIDAA'])
            ->orWhere('name', 'like', 'Assistant CID Chief for Academic Affairs%')
            ->pluck('id');

        return LoadAssignment::whereIn('designation_id', $designationIds)
            ->where('user_id', $user->id)
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))
            ->exists();
    }

    /**
     * Resolve the record for the given type and id.
     * Returns [modelClass, record].
     * Aborts 404 if not found.
     */
    private function resolveRecord(string $type, int $id): array
    {
        switch ($type) {
            case 'it_job_requests':
                $record = ITJobRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [ITJobRequest::class, $record];

            case 'vehicle_requests':
                $record = VehicleRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [VehicleRequest::class, $record];

            case 'facility_requests':
                $record = FacilityRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [FacilityRequest::class, $record];

            case 'work_requests':
                $record = WorkRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [WorkRequest::class, $record];

            case 'service_requests':
                $record = ServiceRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [ServiceRequest::class, $record];

            case 'messengerial_requests':
                $record = MessengerialRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [MessengerialRequest::class, $record];

            case 'gate_passes':
                $record = DB::table('gatepass')->where('id', $id)->first();
                if (! $record) {
                    abort(404);
                }

                return ['gatepass', $record];

            case 'leave_applications':
                $record = LeaveApplication::find($id);
                if (! $record) {
                    abort(404);
                }

                return [LeaveApplication::class, $record];

            case 'pms_schedules':
                $record = PMS::find($id);
                if (! $record) {
                    abort(404);
                }

                return [PMS::class, $record];

            case 'class_schedules':
                $record = ClassScheduleApprovalBatch::find($id);
                if (! $record) {
                    abort(404);
                }

                return [ClassScheduleApprovalBatch::class, $record];

            case 'computer_lab_schedules':
                $record = ComputerLabScheduleApproval::find($id);
                if (! $record) {
                    abort(404);
                }

                return [ComputerLabScheduleApproval::class, $record];

            case 'employee_function_requests':
                $record = \App\Models\EmployeeFunctionRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\EmployeeFunctionRequest::class, $record];

            case 'assessment_deletion_requests':
                $record = ClassRecordAssessmentDeletionRequest::find($id);
                if (! $record) {
                    abort(404);
                }

                return [ClassRecordAssessmentDeletionRequest::class, $record];

            case 'class_record_quarters':
            case 'class_record_unlock_requests':
                $record = ClassRecordQuarterApproval::with('classRecord')
                    ->where('type', $type === 'class_record_quarters' ? ClassRecordQuarterApproval::TYPE_SUBMISSION : ClassRecordQuarterApproval::TYPE_UNLOCK)
                    ->find($id);
                if (! $record) {
                    abort(404);
                }

                return [ClassRecordQuarterApproval::class, $record];

            case 'wat_reviews':
                $record = \App\Models\ClassRecord\WatReview::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ClassRecord\WatReview::class, $record];

            case 'scm_packet_signatures':
                $record = \App\Models\SCM\ScmPacket::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\SCM\ScmPacket::class, $record];

            case 'alp_cycles':
                $record = \App\Models\ALP\AlpProgramCycle::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ALP\AlpProgramCycle::class, $record];

            case 'alp_activities':
                $record = \App\Models\ALP\AlpActivity::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ALP\AlpActivity::class, $record];

            case 'alp_anecdotals':
                $record = \App\Models\ALP\AlpAnecdotalReport::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ALP\AlpAnecdotalReport::class, $record];

            case 'alp_certificates':
                $record = \App\Models\ALP\AlpProgramCycle::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ALP\AlpProgramCycle::class, $record];

            case 'alp_reports':
                $record = \App\Models\ALP\AlpReport::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ALP\AlpReport::class, $record];

            case 'ila_compliance_summaries':
                $record = \App\Models\ClassRecord\IlaComplianceSummary::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ClassRecord\IlaComplianceSummary::class, $record];

            case 'ila_monitoring_reports':
                $record = \App\Models\ClassRecord\IlaMonitoringReport::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ClassRecord\IlaMonitoringReport::class, $record];

            case 'rh_housekeeping_batches':
                $record = \App\Models\ResidenceHall\RhHousekeepingBatch::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\ResidenceHall\RhHousekeepingBatch::class, $record];

            case 'submission_rating_reports':
                $record = \App\Models\SubmissionRating\SubmissionRatingReport::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\SubmissionRating\SubmissionRatingReport::class, $record];

            case 'work_substitution_plans':
                $record = \App\Models\WorkSubstitution\WorkSubstitutionPlan::find($id);
                if (! $record) {
                    abort(404);
                }

                return [\App\Models\WorkSubstitution\WorkSubstitutionPlan::class, $record];

            case 'hr_document_requests':
                $record = HrDocumentRequest::with('type')->find($id);
                if (! $record) {
                    abort(404);
                }

                return [HrDocumentRequest::class, $record];

            case 'coa_requests':
                $record = CoaVisit::employeeRequests()->with(['certificates', 'requester:id,name,position'])->find($id);
                if (! $record) {
                    abort(404);
                }

                return [CoaVisit::class, $record];
        }

        abort(404);
    }

    /**
     * Verify the authenticated user is authorised to act on this record.
     */
    /**
     * Own authority first. Otherwise, for a type that honours delegation, the first delegator whose authority
     * this person holds (an in-force approvals delegation) and who could act on this item; never the delegate's
     * own request. Marks the request via ActingFor so the module checks the delegator's authority.
     */
    private function authoriseApproveOrDelegated(Request $request, string $type, $record): void
    {
        $user = $request->user();
        try {
            $this->authoriseApprove($user, $type, $record);

            return;
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 403 || ! in_array($type, (array) config('delegation.honoured_types', []), true)) {
                throw $e;
            }
        }

        $authority = app(ApprovalAuthority::class);
        $requesterId = $this->requesterIdOf($type, $record);
        foreach ($authority->actingForIds($user) as $delegatorId) {
            $delegator = User::find($delegatorId);
            if (! $delegator) {
                continue;
            }
            try {
                $this->authoriseApprove($delegator, $type, $record);
            } catch (HttpException) {
                continue;
            }
            if ($requesterId !== null && $requesterId === (int) $delegatorId) {
                continue;   // never approve the delegator's own request by proxy
            }
            if ($this->alreadyActedOn($record, $user)) {
                continue;   // one person never signs two stages of the same item, even by covering two approvers
            }
            $cap = $authority->capacityFor($user, $delegatorId, $requesterId);
            if ($cap['capacity'] === 'delegated') {
                ActingFor::set($request, $cap['delegation']);

                return;
            }
        }

        abort(403);
    }

    /** Is the signed-in user covering a Division Chief of this requester's division? Sets the acting-for context if so. */
    private function coveredChiefFor(Request $request, ?int $requesterId, $divisionId): bool
    {
        if (! $divisionId) {
            return false;
        }
        $authority = app(ApprovalAuthority::class);
        foreach ($authority->actingForIds($request->user()) as $delegatorId) {
            if ($requesterId !== null && $requesterId === (int) $delegatorId) {
                continue;   // never decide the delegator's own request by proxy
            }
            if (! Division::where('id', $divisionId)->where('division_chief_id', $delegatorId)->exists()) {
                continue;
            }
            $cap = $authority->capacityFor($request->user(), $delegatorId, $requesterId);
            if ($cap['capacity'] === 'delegated') {
                ActingFor::set($request, $cap['delegation']);

                return true;
            }
        }

        return false;
    }

    /** Has this user already put their name to the record (any *_by / *_by_id column except returns and edits)? */
    private function alreadyActedOn($record, $user): bool
    {
        $attributes = $record instanceof \Illuminate\Database\Eloquent\Model ? $record->getAttributes() : get_object_vars($record);
        foreach ($attributes as $column => $value) {
            if ($value !== null && preg_match('/_by(_id)?$/', (string) $column) && ! preg_match('/^(returned|updated)_by/', (string) $column) && (int) $value === (int) $user->id) {
                return true;
            }
        }

        return false;
    }

    private function requesterIdOf(string $type, $record): ?int
    {
        $id = $record->requestor_id ?? $record->requester_id ?? $record->user_id ?? $record->prepared_by_id ?? $record->requested_by_id ?? $record->created_by ?? $record->teacher_id
            ?? ($record->classRecord->teacher_id ?? null) ?? null;
        if (! $id && ! empty($record->badgeNumber)) {
            $id = User::whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $record->badgeNumber])->value('id');   // gate passes name the requester by badge
        }

        return $id ? (int) $id : null;
    }

    /** After a delegated action that did not fail, put it in the delegation ledger. */
    private function recordIfDelegated(Request $request, string $action, string $type, $record, $response)
    {
        $delegation = ActingFor::delegation($request);
        $failed = $response instanceof \Illuminate\Http\JsonResponse ? $response->getStatusCode() >= 400
            : (session()->has('error') || ($response instanceof \Illuminate\Http\RedirectResponse && session()->has('errors')));
        if ($delegation && ! $failed) {
            try {
                app(ApprovalAuthority::class)->record($request->user(), $delegation, $action, $record, ucwords(str_replace('_', ' ', rtrim($type, 's'))).' #'.($record->id ?? ''));
            } catch (\Throwable $e) {
                // The decision already happened; never turn it into an error for the user, but make the gap loud.
                logger()->error('Delegated action NOT ledgered', ['type' => $type, 'id' => $record->id ?? null, 'delegation' => $delegation->id, 'error' => $e->getMessage()]);
            }
        }

        return $response;
    }

    private function authoriseApprove($user, string $type, $record): void
    {
        $isDC = $user->hasRole('DivisionChief') || $user->hasRole('Administrator');
        $isFAD = str_contains($user->position ?? '', 'FAD') || $user->hasRole('FAD Chief') || $user->hasRole('Administrator');
        $isGSU = $user->hasRole('GSU Head') || $user->hasRole('Administrator');
        $isOCD = $user->hasRole('OCD') || $user->hasRole('Administrator');
        $isHR = $user->hasPermission('hr.leave.approve') || $user->hasRole('Administrator');

        switch ($type) {
            case 'it_job_requests':
                if ($isDC && (int) $record->divisionchief_id === (int) $user->id) {
                    break;
                }
                if ($isOCD) {
                    break;
                }
                abort(403);

            case 'vehicle_requests':
                if ($isDC) {
                    $canAct = (int) ($record->division_chief_id ?? 0) === (int) $user->id;
                    if (! $canAct) {
                        $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
                        $canAct = $divisionIds->isNotEmpty()
                            && User::where('id', $record->requestor_id)
                                ->whereIn('division_id', $divisionIds)->exists();
                    }
                    if ($canAct) {
                        break;
                    }
                }
                if ($isGSU || $isOCD) {
                    break;
                }
                abort(403);

            case 'facility_requests':
                if ($isDC) {
                    $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
                    $canAct = $divisionIds->isNotEmpty()
                        && User::where('id', $record->requestor_id)
                            ->whereIn('division_id', $divisionIds)->exists();
                    if ($canAct) {
                        break;
                    }
                }
                if ($isFAD || $isGSU || $isOCD) {
                    break;
                }
                abort(403);

            case 'work_requests':
                if ($isDC) {
                    $canAct = (int) ($record->division_chief_id ?? 0) === (int) $user->id;
                    if (! $canAct) {
                        $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
                        $canAct = $divisionIds->isNotEmpty()
                            && User::where('id', $record->requester_id)
                                ->whereIn('division_id', $divisionIds)->exists();
                    }
                    if ($canAct) {
                        break;
                    }
                }
                if ($isFAD || $isGSU) {
                    break;
                }
                abort(403);

            case 'service_requests':
                if ($isDC) {
                    $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
                    $canAct = $divisionIds->isNotEmpty()
                        && User::where('id', $record->requestor_id)
                            ->whereIn('division_id', $divisionIds)->exists();
                    if ($canAct) {
                        break;
                    }
                }
                if ($isFAD) {
                    break;
                }
                abort(403);

            case 'messengerial_requests':
                if (($isDC || $isOCD) && (int) ($record->division_chief_id ?? 0) === (int) $user->id) {
                    break;
                }
                if ($user->hasRole('Administrator')) {
                    break;
                }
                abort(403);

            case 'gate_passes':
                // The Unit Head the pass was routed to (QMS 4.10 step 2).
                if ($record->status === 'Unit Head Pending' && ((int) ($record->unit_head_id ?? 0) === (int) $user->id || $user->hasRole('Administrator'))) {
                    break;
                }
                if ($isDC) {
                    $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
                    $requester = DB::table('users')
                        ->whereRaw('CAST(badge_id AS CHAR) = ?', [(string) $record->badgeNumber])
                        ->first();
                    if ($requester && in_array($requester->division_id, $divisionIds->toArray())) {
                        break;
                    }
                }
                if ($isOCD) {
                    break;
                }
                abort(403);

            case 'leave_applications':
                // HR officers (with hr.leave.approve permission) can act on any leave
                if ($user->hasPermission('hr.leave.approve') && ! $user->hasRole('DivisionChief')) {
                    break;
                }
                // Academic Unit Head (or CID Chief, for an AUH's own leave) may
                // act on this specific applicant if they are the resolved
                // recommender — identity-based, no dedicated "AUH" RBAC role
                // exists. Mirrors LeaveApplicationController::approve()'s
                // academic_unit_head stage check exactly.
                if ($this->isAuhRecommenderFor($user, $record)) {
                    break;
                }
                // Division Chiefs may only act on their own division's employees
                if ($isDC) {
                    $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id');
                    $applicantDivisionId = $record->user?->division_id;
                    if ($applicantDivisionId && $divisionIds->contains($applicantDivisionId)) {
                        break;
                    }
                }
                if ($user->isSuperAdmin()) {
                    break;
                }
                abort(403);

            case 'pms_schedules':
                if ($isOCD) {
                    break;
                }
                abort(403);

            case 'class_schedules':
                if ($isOCD) {
                    break;
                }
                abort(403);

            case 'computer_lab_schedules':
                if ($user->hasRole('CID Chief') || $user->isSuperAdmin()) {
                    break;
                }
                abort(403);

            case 'employee_function_requests':
                // A finished request falls through so checkPending() answers 409 "already acted upon".
                if (! $record->isPending() || app(\App\Services\EmployeeFunctionRequestService::class)->canDecide($user, $record)) {
                    break;
                }
                abort(403);

            case 'assessment_deletion_requests':
                if ($this->holdsAcidaaDesignation($user) || $user->isSuperAdmin()) {
                    break;
                }
                abort(403);

            case 'class_record_quarters':
            case 'class_record_unlock_requests':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                if (! $record->isOpen()
                    || app(\App\Services\ClassRecord\QuarterApprovalService::class)->actingStage($record, $user) !== null) {
                    break;
                }
                abort(403);

            case 'wat_reviews':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                if (! $record->isOpen()
                    || app(\App\Services\ClassRecord\WatReviewService::class)->actingStage($record, $user) !== null) {
                    break;
                }
                abort(403);

            case 'scm_packet_signatures':
                // Only the people the packet is waiting on; a packet that already moved on falls through to the 409.
                $signing = app(\App\Services\SCM\ScmSigningService::class);
                if (! in_array($record->status, ['submitted', 'checked'], true) || $signing->rolesFor($user, $record) !== [] || $signing->teacherPending($user, $record)) {
                    break;
                }
                abort(403, 'This packet is not waiting for your signature.');

            case 'alp_cycles':
                // A package that already moved on falls through to the 409.
                $access = app(\App\Services\ALP\AlpAccessService::class);
                if ($access->actingAction($user, $record) !== null
                    || ! (in_array($record->status, ['pending_coordinator', 'reviewed', 'recommended'], true) || in_array($record->status, ['accredited', 'closed'], true))) {
                    break;
                }
                abort(403, 'This ALP package is not waiting for you.');

            case 'alp_anecdotals':
                if ($record->status !== 'awaiting_cid' || app(\App\Services\ALP\AlpAnecdotalService::class)->canNote($record, $user)) {
                    break;
                }
                abort(403, 'This report is not waiting for your signature.');

            case 'alp_certificates':
                $certificates = app(\App\Services\ALP\AlpCertificateService::class);
                if (! in_array($certificates->stage($record), ['coordinator', 'cid'], true) || $certificates->canSign($record, $user)) {
                    break;
                }
                abort(403, 'These certificates are not waiting for your signature.');

            case 'alp_reports':
                if ($record->status !== 'submitted' || app(\App\Services\ALP\AlpReportSigningService::class)->canSign($record, $user)) {
                    break;
                }
                abort(403, 'This report is not waiting for your signature.');

            case 'alp_activities':
                if ($record->status !== 'submitted' || $user->isSuperAdmin() || $user->hasPermission('alp.approve')) {
                    break;
                }
                abort(403);

            case 'ila_compliance_summaries':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                if (! $record->isOpen()
                    || app(\App\Services\ClassRecord\IlaComplianceSummaryService::class)->actingStage($record, $user) !== null) {
                    break;
                }
                abort(403);

            case 'ila_monitoring_reports':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                if (! $record->isOpen()
                    || app(\App\Services\ClassRecord\IlaMonitoringReportService::class)->actingStage($record, $user) !== null) {
                    break;
                }
                abort(403);

            case 'rh_housekeeping_batches':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                $hk = app(\App\Services\ResidenceHall\HousekeepingChecklistService::class);
                if ($record->status !== \App\Models\ResidenceHall\RhHousekeepingBatch::SUBMITTED
                    || ($hk->canReview($user) && $hk->canAccessHall($user, $record->residence_hall))) {
                    break;
                }
                abort(403);

            case 'submission_rating_reports':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                if (! $record->isOpen()
                    || app(\App\Services\SubmissionRating\SubmissionRatingReportService::class)->actingStage($record, $user) !== null) {
                    break;
                }
                abort(403);

            case 'work_substitution_plans':
                // A finished item falls through so checkPending() answers 409 "already acted upon".
                if ($record->status !== \App\Models\WorkSubstitution\WorkSubstitutionPlan::STATUS_SUBMITTED
                    || app(\App\Services\WorkSubstitution\WorkSubstitutionPlanService::class)->canApprove($record, $user)) {
                    break;
                }
                abort(403);

            case 'hr_document_requests':
                if ($isOCD && $user->hasPermission('hr.document-requests.ocd-approve')) {
                    break;
                }
                abort(403);

            case 'coa_requests':
                if ($isOCD && $user->hasPermission('coa.approve')) {
                    break;
                }
                abort(403);
        }
    }

    /**
     * Check the record is still in a pending state. Return 409 if already acted upon.
     */
    private function checkPending(string $type, $record): void
    {
        $pendingStatuses = [
            'it_job_requests' => ['Pending Division Chief Approval', 'Pending OCD Approval'],
            'vehicle_requests' => ['Pending', 'Pending FAD Approval', 'FAD Approved', 'Approved'],
            'facility_requests' => ['Pending', 'Pending FAD Approval', 'Pending OCD Approval'],
            'work_requests' => ['Pending', 'Pending GSU Approval', 'GSU Approved', 'Pending FAD Approval'],
            'service_requests' => ['Pending', 'Approved'],
            'messengerial_requests' => ['Pending Division Chief Approval'],
            'gate_passes' => ['Unit Head Pending', 'Pending', 'Division Approved'],
            'leave_applications' => ['pending', 'hr_verified', 'auh_verified', 'forwarded'],
            'pms_schedules' => ['pending'],
            'class_schedules' => ['pending_ocd'],
            'computer_lab_schedules' => ['pending_approval'],
            'assessment_deletion_requests' => ['pending'],
            'employee_function_requests' => ['pending'],
            'class_record_quarters' => ClassRecordQuarterApproval::OPEN_STATUSES,
            'class_record_unlock_requests' => ClassRecordQuarterApproval::OPEN_STATUSES,
            'wat_reviews' => \App\Models\ClassRecord\WatReview::OPEN_STATUSES,
            'ila_compliance_summaries' => \App\Models\ClassRecord\IlaComplianceSummary::OPEN_STATUSES,
            'ila_monitoring_reports' => \App\Models\ClassRecord\IlaMonitoringReport::OPEN_STATUSES,
            'rh_housekeeping_batches' => [\App\Models\ResidenceHall\RhHousekeepingBatch::SUBMITTED],
            'submission_rating_reports' => \App\Models\SubmissionRating\SubmissionRatingReport::OPEN_STATUSES,
            'work_substitution_plans' => ['submitted'],
            'hr_document_requests' => ['pending_ocd_approval'],
            'coa_requests' => ['requested'],
            'scm_packet_signatures' => ['submitted', 'checked'],
            // accredited/closed: only the ACIDSA's late signature, which authorizeAction() has already checked.
            'alp_cycles' => ['pending_coordinator', 'reviewed', 'recommended', 'accredited', 'closed'],
            'alp_activities' => ['submitted'],
            'alp_reports' => ['submitted'],
            // The batch is the club's closed cycle; which certificates are pending is checked by the service.
            'alp_certificates' => ['closed'],
            'alp_anecdotals' => ['awaiting_cid'],
        ];

        $allowed = $pendingStatuses[$type] ?? [];
        $status = $type === 'pms_schedules' ? ($record->approval_status ?? '') : ($record->status ?? '');

        if (! in_array($status, $allowed, true)) {
            abort(409, 'This request has already been acted upon.');
        }
    }

    /**
     * Delegate the approve action to the existing per-module controller method.
     * Uses the record's current status to determine which approval stage is being acted on.
     */
    private function delegateApprove(Request $request, string $type, $record)
    {
        $user = $request->user();
        $status = $record->status ?? '';
        $isFAD = str_contains($user->position ?? '', 'FAD');

        switch ($type) {
            case 'it_job_requests':
                if ($status === 'Pending Division Chief Approval') {
                    $request->merge(['action' => 'approve']);

                    return app(ITJobRequestController::class)
                        ->approveByDivisionChief($request, $record);
                }
                $request->merge(['action' => 'approve']);

                return app(ITJobRequestController::class)
                    ->approveByOCD($request, $record);

            case 'vehicle_requests':
                if ($status === 'Pending') {
                    return app(VehicleRequestController::class)
                        ->approveInApp($request, $record);
                }
                if ($status === 'Pending FAD Approval') {
                    $request->merge(['action' => 'approve']);

                    return app(VehicleRequestController::class)
                        ->fadApproveInApp($request, $record);
                }
                $request->merge(['action' => 'approve']);

                return app(VehicleRequestController::class)
                    ->approveByOCDInApp($request, $record);

            case 'facility_requests':
                if ($status === 'Pending') {
                    return app(FacilityRequestController::class)
                        ->approveInApp($request, $record);
                }
                $request->merge(['action' => 'approve']);

                return app(FacilityRequestController::class)
                    ->ocdAction($request, $record);

            case 'work_requests':
                if ($status === 'Pending') {
                    return app(WorkRequestController::class)
                        ->approveInApp($request, $record);
                }
                if ($status === 'Pending GSU Approval') {
                    return app(WorkRequestController::class)
                        ->approveInAppGSU($request, $record);
                }
                // GSU Approved → FAD action
                $request->merge(['action' => 'approve']);

                return app(WorkRequestController::class)
                    ->fadAction($request, $record);

            case 'service_requests':
                if ($status === 'Pending') {
                    return app(ServiceRequestController::class)
                        ->approveInApp($request, $record);
                }
                // Approved (DC done) → FAD action
                $request->merge(['action' => 'approve']);

                return app(ServiceRequestController::class)
                    ->fadAction($request, $record);

            case 'messengerial_requests':
                $request->merge(['action' => 'approve']);

                // OCD acts as Division Chief for OCD-division requestors — always use divisionChiefAction
                return app(MessengerialController::class)
                    ->divisionChiefAction($request, $record);

            case 'gate_passes':
                if ($status === 'Unit Head Pending') {
                    $request->merge(['action' => 'approve']);

                    return app(GatePassController::class)->decideAsUnitHead($request, $record->id);
                }
                if ($status === 'Division Approved') {
                    $request->merge(['action' => 'approve']);

                    return app(GatePassController::class)
                        ->approveByOCDInApp($request, $record->id);
                }
                // Division Chief approval: run update() for side effects (signing, notifications, DTR)
                // but don't return its JSON response — redirect back instead.
                $request->merge(['status' => 'Division Approved']);

                return $this->gatePassDivisionChiefDecision($request, $record->id, 'Approved', 'Gate pass approved.');

            case 'leave_applications':
                $stage = $this->resolveLeaveStage(ActingFor::approver($request), $record);
                $action = match ($stage) {
                    'hr_officer' => 'certified',
                    'academic_unit_head' => 'recommended',
                    'division_chief' => 'forwarded',
                    default => 'approved',
                };
                $request->merge(['stage' => $stage, 'action' => $action]);

                return app(LeaveApplicationController::class)
                    ->approve($request, $record);

            case 'pms_schedules':
                return app(PMSController::class)
                    ->approveByOCD($request, $record);

            case 'class_schedules':
                return app(ClassScheduleApprovalController::class)
                    ->approve($request, $record);

            case 'computer_lab_schedules':
                return app(ComputerLabScheduleApprovalController::class)
                    ->approve($request, $record);

            case 'employee_function_requests':
                $request->validate(['plan_ids' => 'nullable|array', 'plan_ids.*' => 'integer']);
                app(\App\Services\EmployeeFunctionRequestService::class)->approve($user, $record, $request->input('plan_ids'));

                return back()->with('success', 'Request approved.');

            case 'assessment_deletion_requests':
                return app(ClassRecordAssessmentController::class)
                    ->approveDeletionRequest($request, $record);

            case 'class_record_quarters':
            case 'class_record_unlock_requests':
                app(\App\Services\ClassRecord\QuarterApprovalService::class)
                    ->approve($record, $user, $request->input('pin'), authority: ActingFor::approver($request));

                return back()->with('success', $record->fresh()->status === ClassRecordQuarterApproval::STATUS_APPROVED
                    ? 'Approved and signed.'
                    : 'Signed and forwarded to the next approver.');

            case 'wat_reviews':
                $reviewed = app(\App\Services\ClassRecord\WatReviewService::class)
                    ->approve($record, $user, $request->input('pin'), authority: ActingFor::approver($request));

                return back()->with('success', $reviewed->status === \App\Models\ClassRecord\WatReview::STATUS_APPROVED
                    ? 'Weekly Assessment Tracker approved and signed.'
                    : 'Signed and forwarded to the CID Chief.');

            case 'ila_compliance_summaries':
                $noted = app(\App\Services\ClassRecord\IlaComplianceSummaryService::class)
                    ->approve($record, $user, $request->input('pin'), authority: ActingFor::approver($request));

                return back()->with('success', $noted->status === \App\Models\ClassRecord\IlaComplianceSummary::STATUS_APPROVED
                    ? 'Summary of ILA Compliance noted and signed.'
                    : 'Noted and forwarded to the Campus Director.');

            case 'ila_monitoring_reports':
                $signed = app(\App\Services\ClassRecord\IlaMonitoringReportService::class)
                    ->approve($record, $user, $request->input('pin'), authority: ActingFor::approver($request));

                return back()->with('success', $signed->status === \App\Models\ClassRecord\IlaMonitoringReport::STATUS_APPROVED
                    ? 'ILA Monitoring Report approved and signed.'
                    : 'Signed and forwarded to the next signer.');

            case 'rh_housekeeping_batches':
                app(\App\Services\ResidenceHall\HousekeepingChecklistService::class)
                    ->conform($user, $record->id, (string) $request->input('remarks'), $request->input('pin'), ActingFor::approver($request));

                return back()->with('success', 'Good Housekeeping Checklist conformed and signed.');

            case 'submission_rating_reports':
                $acked = app(\App\Services\SubmissionRating\SubmissionRatingReportService::class)
                    ->approve($record, $user, $request->input('pin'), authority: ActingFor::approver($request));

                return back()->with('success', $acked->status === \App\Models\SubmissionRating\SubmissionRatingReport::STATUS_ACKNOWLEDGED
                    ? 'Submission Rating Report acknowledged and signed.'
                    : 'Reviewed and forwarded to the CID Chief.');

            case 'work_substitution_plans':
                app(\App\Services\WorkSubstitution\WorkSubstitutionPlanService::class)
                    ->approve($record, $user, $request->input('pin'), authority: ActingFor::approver($request));

                return back()->with('success', 'Work Substitution Plan approved and signed. The substitutes have been notified.');

            case 'hr_document_requests':
                app(HrDocumentRequestService::class)
                    ->approveByOcd($record, $user, (string) $request->input('pin'));

                return back()->with('success', 'HR document request approved and signed.');

            case 'scm_packet_signatures':
                $roles = app(\App\Services\SCM\ScmSigningService::class)->signOff($record, $user, $request->input('pin'));

                return back()->with('success', 'SCM packet signed as '.implode(', ', array_map(fn ($r) => str_replace('_', ' ', $r), $roles)).'.');

            case 'alp_cycles':
                $action = app(\App\Services\ALP\AlpAccessService::class)->actingAction($user, $record);
                $request->merge(['action' => $action, 'pin' => $request->input('pin')]);
                app(\App\Http\Controllers\ALP\AlpController::class)->transition($request, $record);

                return back()->with('success', match ($action) {
                    'review' => 'ALP package reviewed and signed. The DSA Chief has been notified.',
                    'recommend' => 'ALP package recommended and signed. The Campus Director has been notified.',
                    'late_recommend' => 'Recommendation signed. The ALP stays accredited.',
                    default => 'ALP accredited and signed.',
                });

            case 'alp_activities':
                $request->merge(['action' => 'approve']);
                app(\App\Http\Controllers\ALP\AlpController::class)->activityAction($request, $record->cycle, $record);

                return back()->with('success', 'ALP activity approved and signed.');

            case 'alp_anecdotals':
                app(\App\Services\ALP\AlpAnecdotalService::class)->note($record, $user, $request->input('pin'), $request->input('remarks'));

                return back()->with('success', 'Anecdotal report noted and signed.');

            case 'alp_certificates':
                $count = app(\App\Services\ALP\AlpCertificateService::class)->sign($record, $user, $request->input('pin'));

                return back()->with('success', "{$count} certificate(s) approved and signed.");

            case 'alp_reports':
                app(\App\Services\ALP\AlpReportSigningService::class)->sign($record, $user, $request->input('pin'));

                return back()->with('success', 'ALP report signed.');

            case 'coa_requests':
                app(CoaRequestService::class)
                    ->approveByOcd($record, $user, $request->input('pin'));

                return back()->with('success', 'Certificate of Appearance request approved — certificates are being issued and emailed.');
        }

        abort(404);
    }

    /**
     * Delegate the decline action to the existing per-module controller method.
     * Uses the record's current status to determine which approval stage is being acted on.
     */
    private function delegateDecline(Request $request, string $type, $record)
    {
        $user = $request->user();
        $status = $type === 'pms_schedules' ? ($record->approval_status ?? '') : ($record->status ?? '');

        switch ($type) {
            case 'it_job_requests':
                if ($status === 'Pending Division Chief Approval') {
                    $request->merge(['action' => 'reject']);

                    return app(ITJobRequestController::class)
                        ->approveByDivisionChief($request, $record);
                }
                $request->merge(['action' => 'reject']);

                return app(ITJobRequestController::class)
                    ->approveByOCD($request, $record);

            case 'vehicle_requests':
                if ($status === 'Pending') {
                    return app(VehicleRequestController::class)
                        ->declineInApp($request, $record);
                }
                if ($status === 'Pending FAD Approval') {
                    $request->merge(['action' => 'reject']);

                    return app(VehicleRequestController::class)
                        ->fadApproveInApp($request, $record);
                }
                $request->merge(['action' => 'reject']);

                return app(VehicleRequestController::class)
                    ->approveByOCDInApp($request, $record);

            case 'facility_requests':
                if ($status === 'Pending') {
                    return app(FacilityRequestController::class)
                        ->declineInApp($request, $record);
                }
                $request->merge(['action' => 'reject']);

                return app(FacilityRequestController::class)
                    ->ocdAction($request, $record);

            case 'work_requests':
                if ($status === 'Pending') {
                    return app(WorkRequestController::class)
                        ->declineInApp($request, $record);
                }
                if ($status === 'Pending GSU Approval') {
                    return app(WorkRequestController::class)
                        ->declineInAppGSU($request, $record);
                }
                $request->merge(['action' => 'reject']);

                return app(WorkRequestController::class)
                    ->fadAction($request, $record);

            case 'service_requests':
                if ($status === 'Pending') {
                    return app(ServiceRequestController::class)
                        ->declineInApp($request, $record);
                }
                $request->merge(['action' => 'reject']);

                return app(ServiceRequestController::class)
                    ->fadAction($request, $record);

            case 'messengerial_requests':
                $request->merge(['action' => 'reject']);

                // OCD acts as Division Chief for OCD-division requestors — always use divisionChiefAction
                return app(MessengerialController::class)
                    ->divisionChiefAction($request, $record);

            case 'gate_passes':
                if ($status === 'Unit Head Pending') {
                    $request->merge(['action' => 'reject']);

                    return app(GatePassController::class)->decideAsUnitHead($request, $record->id);
                }
                if ($status === 'Division Approved') {
                    $request->merge(['action' => 'reject']);

                    return app(GatePassController::class)
                        ->approveByOCDInApp($request, $record->id);
                }
                $request->merge([
                    'status' => 'Division Declined',
                    'decline_reason' => $request->input('reason'),
                ]);

                return $this->gatePassDivisionChiefDecision($request, $record->id, 'Division Declined', 'Gate pass declined.');

            case 'leave_applications':
                // The reason is what the employee reads, so it becomes the stage's remarks and must be a real one.
                $request->validate(['reason' => 'required|string|min:'.LeaveApplicationController::MIN_DECLINE_REASON.'|max:500']);
                $stage = $this->resolveLeaveStage(ActingFor::approver($request), $record);
                $request->merge(['stage' => $stage, 'action' => 'rejected', 'remarks' => trim((string) $request->input('reason'))]);

                return app(LeaveApplicationController::class)
                    ->approve($request, $record);

            case 'pms_schedules':
                return app(PMSController::class)
                    ->declineByOCD($request, $record);

            case 'class_schedules':
                $request->merge(['reason' => $request->input('reason')]);

                return app(ClassScheduleApprovalController::class)
                    ->returnForRevision($request, $record);

            case 'computer_lab_schedules':
                $request->merge(['reason' => $request->input('reason')]);

                return app(ComputerLabScheduleApprovalController::class)
                    ->returnForRevision($request, $record);

            case 'employee_function_requests':
                app(\App\Services\EmployeeFunctionRequestService::class)->decline($user, $record, (string) $request->input('reason'));

                return back()->with('success', 'Request declined.');

            case 'assessment_deletion_requests':
                return app(ClassRecordAssessmentController::class)
                    ->declineDeletionRequest($request, $record);

            case 'class_record_quarters':
            case 'class_record_unlock_requests':
                app(\App\Services\ClassRecord\QuarterApprovalService::class)
                    ->returnToTeacher($record, $user, (string) $request->input('reason'), authority: ActingFor::approver($request));

                return back()->with('success', 'Returned to the teacher.');

            case 'wat_reviews':
                app(\App\Services\ClassRecord\WatReviewService::class)
                    ->returnReview($record, $user, (string) $request->input('reason'), authority: ActingFor::approver($request));

                return back()->with('success', 'Returned to the Homeroom Coordinator. Teachers can revise the week again.');

            case 'ila_compliance_summaries':
                app(\App\Services\ClassRecord\IlaComplianceSummaryService::class)
                    ->returnReview($record, $user, (string) $request->input('reason'), authority: ActingFor::approver($request));

                return back()->with('success', 'Returned to the ACIDAA.');

            case 'ila_monitoring_reports':
                app(\App\Services\ClassRecord\IlaMonitoringReportService::class)
                    ->returnReview($record, $user, (string) $request->input('reason'), authority: ActingFor::approver($request));

                return back()->with('success', 'Returned to the subject teacher.');

            case 'rh_housekeeping_batches':
                // The inbox returns the whole day; the review page returns individual rooms.
                app(\App\Services\ResidenceHall\HousekeepingChecklistService::class)
                    ->returnAll($user, $record->id, (string) $request->input('reason'), ActingFor::approver($request));

                return back()->with('success', 'Returned to the Dorm Assistant.');

            case 'submission_rating_reports':
                app(\App\Services\SubmissionRating\SubmissionRatingReportService::class)
                    ->returnReview($record, $user, (string) $request->input('reason'), authority: ActingFor::approver($request));

                return back()->with('success', 'Returned to the unit head.');

            case 'work_substitution_plans':
                app(\App\Services\WorkSubstitution\WorkSubstitutionPlanService::class)
                    ->returnToTeacher($record, $user, (string) $request->input('reason'), authority: ActingFor::approver($request));

                return back()->with('success', 'Plan returned to the teacher.');

            case 'hr_document_requests':
                app(HrDocumentRequestService::class)
                    ->returnByOcd($record, $user, $request->input('reason'));

                return back()->with('success', 'HR document request returned to HR for revision.');

            case 'scm_packet_signatures':
                app(\App\Services\SCM\ScmSigningService::class)->returnToAdviser($record, $user, (string) $request->input('reason'));

                return back()->with('success', 'Packet returned to the adviser. Every signature of this round starts over.');

            case 'alp_cycles':
                app(\App\Services\ALP\AlpWorkflowService::class)->transition($record, 'return', $user, (string) $request->input('reason'));

                return back()->with('success', 'ALP package returned to the adviser.');

            case 'alp_activities':
                $request->merge(['action' => 'return', 'remarks' => (string) $request->input('reason')]);
                app(\App\Http\Controllers\ALP\AlpController::class)->activityAction($request, $record->cycle, $record);

                return back()->with('success', 'ALP activity returned to the adviser.');

            case 'alp_anecdotals':
                app(\App\Services\ALP\AlpAnecdotalService::class)->returnReport($record, $user, (string) $request->input('reason'));

                return back()->with('success', 'Anecdotal report returned to the adviser.');

            case 'alp_certificates':
                app(\App\Services\ALP\AlpCertificateService::class)->returnBatch($record, $user, (string) $request->input('reason'));

                return back()->with('success', 'Certificates returned to the adviser.');

            case 'alp_reports':
                app(\App\Services\ALP\AlpReportSigningService::class)->returnReport($record, $user, (string) $request->input('reason'));

                return back()->with('success', 'ALP report returned for revision.');

            case 'coa_requests':
                app(CoaRequestService::class)
                    ->declineByOcd($record, $user, $request->input('reason'));

                return back()->with('success', 'Certificate of Appearance request declined.');
        }

        abort(404);
    }

    /**
     * Determine the leave approval stage based on the user's role and the application's current status.
     */
    private function resolveLeaveStage($user, LeaveApplication $record): string
    {
        if ($user->hasRole('OCD')) {
            return 'campus_director';
        }
        if ($user->hasRole('DivisionChief')) {
            return 'division_chief';
        }
        // Identity-based: the applicant's specific resolved AUH recommender
        // (or CID Chief, for an AUH's own leave) acts at the
        // academic_unit_head stage — checked before falling back to
        // hr_officer so an AUH with no hr.leave.approve permission still
        // resolves correctly.
        if ($this->isAuhRecommenderFor($user, $record)) {
            return 'academic_unit_head';
        }

        // HR Officer
        return 'hr_officer';
    }

    /**
     * Whether $user is the specific resolved Academic Unit Head recommender
     * (or CID Chief, for an AUH's own leave) for this leave application's
     * applicant. Same resolution IPCRWorkflowService::leaveRecommenderFor()
     * and LeaveApplicationController::approve()'s academic_unit_head stage
     * check already use — no dedicated "AUH" RBAC role exists.
     */
    private function isAuhRecommenderFor($user, LeaveApplication $record): bool
    {
        if (! $record->user) {
            return false;
        }

        $ipcrWorkflow = app(IPCRWorkflowService::class);
        if (! $ipcrWorkflow->requiresLeaveAuhRecommendation($record->user)) {
            return false;
        }

        $recommender = $ipcrWorkflow->leaveRecommenderFor($record->user);

        return $recommender && (int) $recommender->id === (int) $user->id;
    }
}
