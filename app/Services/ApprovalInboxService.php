<?php

namespace App\Services;

use App\Support\Approvals\InboxDetails;
use App\Models\ClassRecord\ClassRecordAssessmentDeletionRequest;
use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\ClassRecord\IlaComplianceSummary;
use App\Models\ClassRecord\IlaMonitoringReport;
use App\Models\ClassRecord\WatReview;
use App\Models\WorkSubstitution\WorkSubstitutionPlan;
use App\Models\ComputerLabScheduleApproval;
use App\Models\Division;
use App\Services\HR\OcdCancellationScope;
use App\Models\Facility;
use App\Models\FacilityRequest;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\ClassScheduleApprovalBatch;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\Administration\CoaVisit;
use App\Models\HR\HrDocumentRequest;
use App\Models\HR\LeaveApplication;
use App\Models\ITJobRequest;
use App\Models\MessengerialRequest;
use App\Models\PMS;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use App\Services\HR\GatePassPresenter;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ApprovalInboxService
{
    /**
     * @param  bool  $personal  Print mode: list only what is waiting at the stage(s) this person really holds.
     *                          Skips the Administrator "every role at once" union. (A Division Chief's seeded
     *                          `hr.leave.approve` never turns them into an HR Officer, in either mode.)
     */
    public function __construct(private User $user, private bool $personal = false, private bool $withDelegated = true) {}

    /** Permission check that, in personal mode, ignores the Administrator bypass (role grants only). */
    private function holds(string $permission): bool
    {
        if ($this->personal && $this->user->isSuperAdmin()) {
            return $this->user->roles()->whereHas('permissions', fn ($q) => $q->where('name', $permission))->exists();
        }

        return $this->user->hasPermission($permission);
    }

    /**
     * Sum all role-applicable pending counts for the sidebar badge.
     */
    public function totalPendingCount(): int
    {
        $total = 0;
        foreach ($this->getPendingItems() as $tab) {
            $total += $tab['count'];
        }

        return $total;
    }

    /**
     * Counts-only digest of what is waiting, for the sign-in reminder modal. Never carries item details.
     *
     * @return null|array{total:int,overdue:int,oldest_at:?string,tabs:list<array{type:string,label:string,count:int,overdue:int,oldest_at:?string}>}
     */
    public function reminderSummary(): ?array
    {
        $tabs = [];
        $total = 0;
        $overdue = 0;
        $oldest = null;

        foreach ($this->getPendingItems() as $tab) {
            $tabOverdue = 0;
            $tabOldest = null;
            foreach ($tab['items'] as $item) {
                $tabOverdue += ! empty($item['overdue']) ? 1 : 0;
                try {
                    $filed = ! empty($item['filed_at']) ? Carbon::parse($item['filed_at']) : null;
                } catch (\Throwable) {
                    $filed = null;
                }
                if ($filed && (! $tabOldest || $filed->lt($tabOldest))) {
                    $tabOldest = $filed;
                }
            }

            $tabs[] = [
                'type' => $tab['type'], 'label' => $tab['label'], 'count' => $tab['count'],
                'overdue' => $tabOverdue, 'oldest_at' => $tabOldest?->toISOString(),
            ];
            $total += $tab['count'];
            $overdue += $tabOverdue;
            if ($tabOldest && (! $oldest || $tabOldest->lt($oldest))) {
                $oldest = $tabOldest;
            }
        }

        return $total > 0
            ? ['total' => $total, 'overdue' => $overdue, 'oldest_at' => $oldest?->toISOString(), 'tabs' => $tabs]
            : null;
    }

    /**
     * Build the full tabs array with normalised items for each role.
     * Tabs with zero items are excluded.
     */
    public function getPendingItems(): array
    {
        $user = $this->user;
        $tabs = [];

        $isDivisionChief = $user->hasRole('DivisionChief');
        $isFADChief = str_contains($user->position ?? '', 'FAD') || $user->hasRole('FAD Chief');
        $isGSUHead = $user->hasRole('GSU Head');
        $isOCD = $user->hasRole('OCD');
        $isHROfficer = $this->holds('hr.leave.approve');
        $isCidChief = $user->hasRole('CID Chief');
        $isAdmin = $user->hasRole('Administrator');
        // A Division Chief's seeded hr.leave.approve is not an HR Officer's stage: the approve action sends a chief to the
        // division_chief stage, so a pending leave listed here could only ever be refused (ERR-2026-0198). Applies to the
        // screen and the sidebar count as well as print.
        if ($isDivisionChief) {
            $isHROfficer = false;
        }
        $isAcidaa = $this->holdsAcidaaDesignation($user);
        // No dedicated "AUH" RBAC role exists — headship is derived from
        // academic_units.head_user_id (see holdsAcademicUnitHeadship()),
        // matching how the approval action itself is authorized by identity.
        $isAuh = $this->holdsAcademicUnitHeadship($user);

        // Administrator sees all pending items across every module (union of all roles).
        // Personal (print) mode skips this: only the roles the person really holds count.
        if ($isAdmin && $this->personal) {
            $isAdmin = false;
        }
        if ($isAdmin) {
            $isDivisionChief = true;
            $isFADChief = true;
            $isGSUHead = true;
            $isOCD = true;
            $isHROfficer = true;
            $isCidChief = true;
            $isAcidaa = true;
            $isAuh = true;
        }

        // Pre-compute division IDs for DC queries (used in multiple places)
        $divisionIds = [];
        if ($isDivisionChief && ! $isAdmin) {
            $divisionIds = Division::where('division_chief_id', $user->id)->pluck('id')->toArray();
        } elseif ($isAdmin) {
            // Admin sees all divisions
            $divisionIds = Division::pluck('id')->toArray();
        }

        // ── Academic Unit Head ────────────────────────────────────────────────
        // CID teaching faculty's leave must be recommended before it reaches
        // the Division Chief (CID Chief). Recommender is normally the AUH,
        // but an AUH's own leave is recommended by the CID Chief directly
        // instead — see IPCRWorkflowService::leaveRecommenderFor(). No
        // divisionIds scoping — each application is matched against the
        // applicant's *specific* resolved recommender, not just "anyone
        // holding the AUH role".
        if ($isAuh) {
            $ipcrWorkflowForAuh = app(IPCRWorkflowService::class);
            $laAuhItems = LeaveApplication::with(['user:id,name,emp_category,division_id,academic_unit_id,office_id', 'leaveType:id,name,code', 'hrOfficer:id,name'])
                ->where('status', 'hr_verified')
                ->latest()->get()
                ->filter(function ($r) use ($ipcrWorkflowForAuh, $user, $isAdmin) {
                    if (! $r->user || ! $ipcrWorkflowForAuh->requiresLeaveAuhRecommendation($r->user)) {
                        return false;
                    }
                    if ($isAdmin) {
                        return true;
                    }

                    $recommender = $ipcrWorkflowForAuh->leaveRecommenderFor($r->user);

                    return $recommender && (int) $recommender->id === (int) $user->id;
                })
                ->map(fn ($r) => $this->normaliseLeaveApplication($r))
                ->values()->all();
            $this->addTab($tabs, 'leave_applications', 'Leave Applications', $laAuhItems);
        }

        // ── Unit Head (QMS 4.10: checks and signs a gate pass before the Division Chief) ──
        // Matched against the Unit Head the pass was routed to, not "anyone who heads a unit";
        // an Administrator sees every pass waiting on a Unit Head.
        $uhGateQuery = GatePassPresenter::baseQuery()
            ->whereNotNull('users.id')
            ->where('gatepass.status', 'Unit Head Pending');
        if (! $isAdmin) {
            $uhGateQuery->where('gatepass.unit_head_id', $user->id);
        }
        $uhGateRows = $this->gatePassItems($uhGateQuery);
        if ($uhGateRows) {
            $this->addTab($tabs, 'gate_passes', 'Gate Passes', $uhGateRows);
        }

        // ── Division Chief (and Administrator) ───────────────────────────────
        if ($isDivisionChief) {
            // IT Job Requests
            $itQuery = ITJobRequest::with(['user:id,name', 'divisionChief:id,name', 'assignedTo:id,name'])
                ->where('status', 'Pending Division Chief Approval');
            if (! $isAdmin) {
                $itQuery->where('divisionchief_id', $user->id);
            }
            $itItems = $itQuery->latest()->get()
                ->map(fn ($r) => $this->normaliseITJobRequest($r))
                ->values()->all();
            $this->addTab($tabs, 'it_job_requests', 'IT Job Requests', $itItems);

            // Vehicle Requests
            $vrQuery = VehicleRequest::with(['requester:id,name', 'divisionChief:id,name'])
                ->where('status', 'Pending')
                ->where('requestor_id', '<>', $user->id); // never your own request
            if (! $isAdmin) {
                $vrQuery->where(function ($q) use ($user, $divisionIds) {
                    $q->where('division_chief_id', $user->id);
                    if (! empty($divisionIds)) {
                        $q->orWhereHas('requester', fn ($r) => $r->whereIn('division_id', $divisionIds));
                    }
                });
            }
            $vrItems = $vrQuery->latest()->get()
                ->map(fn ($r) => $this->normaliseVehicleRequest($r))
                ->values()->all();
            $this->addTab($tabs, 'vehicle_requests', 'Vehicle Requests', $vrItems);

            // Facility Requests
            $frQuery = FacilityRequest::with('requester:id,name,division_id')
                ->where('status', 'Pending')
                ->where('requestor_id', '<>', $user->id); // never your own request
            if (! $isAdmin && ($isOCD || ! empty($divisionIds))) {
                \App\Support\Rbac\RequestAccess::scopeAwaitingDivisionChief($frQuery, $user, $divisionIds);
            }
            if (! $isAdmin && ! $isOCD && empty($divisionIds)) {
                $frQuery->whereRaw('0 = 1');
            }
            $frItems = $frQuery->latest()->get()
                ->map(fn ($r) => $this->normaliseFacilityRequest($r))
                ->values()->all();
            $this->addTab($tabs, 'facility_requests', 'Facility Requests', $frItems);

            // Work Requests
            $wrQuery = WorkRequest::with(['requester:id,name', 'division:id,name', 'office:id,name'])
                ->where('status', 'Pending')
                ->where('requester_id', '<>', $user->id); // never your own request
            if (! $isAdmin) {
                $wrQuery->where(function ($q) use ($user, $divisionIds) {
                    $q->where('division_chief_id', $user->id);
                    if (! empty($divisionIds)) {
                        $q->orWhereHas('requester', fn ($r) => $r->whereIn('division_id', $divisionIds));
                    }
                });
            }
            $wrItems = $wrQuery->latest()->get()
                ->map(fn ($r) => $this->normaliseWorkRequest($r))
                ->values()->all();
            $this->addTab($tabs, 'work_requests', 'Work Requests', $wrItems);

            // Service Requests
            $srQuery = ServiceRequest::with('requester:id,name,division_id')
                ->where('status', 'Pending')
                ->where('requestor_id', '<>', $user->id); // never your own request
            if (! $isAdmin && ($isOCD || ! empty($divisionIds))) {
                \App\Support\Rbac\RequestAccess::scopeAwaitingDivisionChief($srQuery, $user, $divisionIds, false);
            }
            if (! $isAdmin && ! $isOCD && empty($divisionIds)) {
                $srQuery->whereRaw('0 = 1');
            }
            $srItems = $srQuery->latest()->get()
                ->map(fn ($r) => $this->normaliseServiceRequest($r))
                ->values()->all();
            $this->addTab($tabs, 'service_requests', 'Service Requests', $srItems);

            // Messengerial Requests
            $mrQuery = MessengerialRequest::where('status', 'Pending Division Chief Approval');
            if (! $isAdmin) {
                $mrQuery->where('division_chief_id', $user->id);
            }
            $mrItems = $mrQuery->latest()->get()
                ->map(fn ($r) => $this->normaliseMessengerialRequest($r))
                ->values()->all();
            $this->addTab($tabs, 'messengerial_requests', 'Messengerial Requests', $mrItems);

            // Gate Passes (raw DB — no Eloquent model)
            $gpQuery = GatePassPresenter::baseQuery()
                ->whereNotNull('users.id')
                ->where('gatepass.status', 'Pending');
            if (! $isAdmin && ! empty($divisionIds)) {
                $gpQuery->whereIn('users.division_id', $divisionIds);
            } elseif (! $isAdmin && empty($divisionIds)) {
                $gpQuery->whereRaw('0 = 1');
            }
            $gpRows = $this->gatePassItems($gpQuery);
            $this->addTab($tabs, 'gate_passes', 'Gate Passes', $gpRows);

            // Leave Applications — 'auh_verified' apps already cleared the AUH
            // recommendation stage; 'hr_verified' apps skip straight here unless
            // the applicant still needs an AUH recommendation first.
            $laQuery = LeaveApplication::with(['user:id,name,emp_category,division_id,academic_unit_id,office_id', 'leaveType:id,name,code', 'hrOfficer:id,name', 'academicUnitHead:id,name'])
                ->whereIn('status', ['hr_verified', 'auh_verified']);
            if (! $isAdmin) {
                $laQuery->whereHas('user', fn ($q) => $q->whereIn('division_id', $divisionIds));
            }
            $ipcrWorkflow = app(IPCRWorkflowService::class);
            $laItems = $laQuery->latest()->get()
                ->filter(function ($r) use ($ipcrWorkflow) {
                    if ($r->status === 'auh_verified') {
                        return true;
                    }

                    // status === 'hr_verified': only visible to the DC once
                    // AUH recommendation isn't required for this applicant.
                    return ! $r->user || ! $ipcrWorkflow->requiresLeaveAuhRecommendation($r->user);
                })
                ->map(fn ($r) => $this->normaliseLeaveApplication($r))
                ->values()->all();
            $this->addTab($tabs, 'leave_applications', 'Leave Applications', $laItems);
        }

        // ── FAD Chief ─────────────────────────────────────────────────────────
        if ($isFADChief) {
            $vrFAD = VehicleRequest::with(['requester:id,name', 'divisionChief:id,name'])
                ->where('status', 'Pending FAD Approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseVehicleRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'vehicle_requests', 'Vehicle Requests', $vrFAD);

            $frFAD = FacilityRequest::with('requester:id,name')
                ->where('status', 'Pending FAD Approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseFacilityRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'facility_requests', 'Facility Requests', $frFAD);

            $wrFAD = WorkRequest::with(['requester:id,name', 'division:id,name', 'office:id,name'])
                ->whereIn('status', ['GSU Approved', 'Pending FAD Approval'])->latest()->get()
                ->map(fn ($r) => $this->normaliseWorkRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'work_requests', 'Work Requests', $wrFAD);

            $srFAD = ServiceRequest::with('requester:id,name')
                ->where('status', 'Approved')->latest()->get()
                ->map(fn ($r) => $this->normaliseServiceRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'service_requests', 'Service Requests', $srFAD);
        }

        // ── GSU Head ──────────────────────────────────────────────────────────
        if ($isGSUHead) {
            $vrGSU = VehicleRequest::with(['requester:id,name', 'divisionChief:id,name'])
                ->where('status', 'Approved')->whereNull('driver_id')->latest()->get()
                ->map(fn ($r) => $this->normaliseVehicleRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'vehicle_requests', 'Vehicle Requests', $vrGSU);

            $frGSU = FacilityRequest::with('requester:id,name')
                ->where('status', 'Pending FAD Approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseFacilityRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'facility_requests', 'Facility Requests', $frGSU);

            $wrGSU = WorkRequest::with(['requester:id,name', 'division:id,name', 'office:id,name'])
                ->where('status', 'Pending GSU Approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseWorkRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'work_requests', 'Work Requests', $wrGSU);
        }

        // ── OCD ───────────────────────────────────────────────────────────────
        if ($isOCD) {
            // Escalated Division-Chief stage: a chief cannot approve their own
            // facility/service request, so it lands with the OCD. (When the OCD
            // also holds DivisionChief, the DC block above already covers it.)
            if (! $isDivisionChief) {
                $chiefIds = \App\Support\Rbac\RequestAccess::chiefRequesterIds();
                $frEsc = FacilityRequest::with('requester:id,name,division_id')
                    ->where('status', 'Pending')->where('requestor_id', '<>', $user->id)
                    ->whereIn('requestor_id', $chiefIds)->latest()->get()
                    ->map(fn ($r) => $this->normaliseFacilityRequest($r))->values()->all();
                $this->mergeOrAddTab($tabs, 'facility_requests', 'Facility Requests', $frEsc);
            }

            $hrDocumentRequests = HrDocumentRequest::with(['type', 'requester:id,name,position', 'processor:id,name'])
                ->where('status', 'pending_ocd_approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseHrDocumentRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'hr_document_requests', 'HR Document Requests', $hrDocumentRequests);

            $coaRequests = CoaVisit::employeeRequests()->with(['certificates', 'requester:id,name,position'])
                ->where('status', 'requested')->latest()->get()
                ->map(fn ($r) => $this->normaliseCoaRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'coa_requests', 'Certificates of Appearance', $coaRequests);

            $itOCD = ITJobRequest::with(['user:id,name', 'divisionChief:id,name', 'assignedTo:id,name'])
                ->where('status', 'Pending OCD Approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseITJobRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'it_job_requests', 'IT Job Requests', $itOCD);

            // 'Approved' kept for legacy requests that predate the FAD step
            $vrOCD = VehicleRequest::with(['requester:id,name', 'divisionChief:id,name'])
                ->whereIn('status', ['FAD Approved', 'Approved'])->latest()->get()
                ->map(fn ($r) => $this->normaliseVehicleRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'vehicle_requests', 'Vehicle Requests', $vrOCD);

            $frOCD = FacilityRequest::with('requester:id,name')
                ->where('status', 'Pending OCD Approval')->latest()->get()
                ->map(fn ($r) => $this->normaliseFacilityRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'facility_requests', 'Facility Requests', $frOCD);

            // Messengerial: OCD acts as Division Chief for OCD-division requestors only.
            // When the OCD also holds DivisionChief (or is Administrator) the DC block above
            // already lists them; otherwise list the requests assigned to this OCD here.
            if (! $isDivisionChief) {
                $mrOCD = MessengerialRequest::where('status', 'Pending Division Chief Approval')
                    ->where('division_chief_id', $user->id)->latest()->get()
                    ->map(fn ($r) => $this->normaliseMessengerialRequest($r))->values()->all();
                $this->mergeOrAddTab($tabs, 'messengerial_requests', 'Messengerial Requests', $mrOCD);
            }

            $gpOCD = $this->gatePassItems(GatePassPresenter::baseQuery()->where('gatepass.status', 'Division Approved'));
            $this->mergeOrAddTab($tabs, 'gate_passes', 'Gate Passes', $gpOCD);

            $laOCD = LeaveApplication::with(['user:id,name', 'leaveType:id,name,code', 'hrOfficer:id,name', 'academicUnitHead:id,name', 'divisionChief:id,name'])
                ->where('status', 'forwarded')->latest()->get()
                ->map(fn ($r) => $this->normaliseLeaveApplication($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'leave_applications', 'Leave Applications', $laOCD);

            $pmsOCD = PMS::with('createdBy:id,name')
                ->where('approval_status', 'pending')->latest()->get()
                ->map(fn ($r) => $this->normalisePms($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'pms_schedules', 'PMS Schedules', $pmsOCD);

            $scheduleBatches = ClassScheduleApprovalBatch::with(['academicTerm.schoolYear', 'submitter:id,name'])
                ->where('status', 'pending_ocd')->latest()->get()
                ->map(fn ($batch) => $this->normaliseClassSchedule($batch))->values()->all();
            $this->mergeOrAddTab($tabs, 'class_schedules', 'Class Schedules', $scheduleBatches);
        }

        // ── CID Chief ─────────────────────────────────────────────────────────
        if ($isCidChief) {
            $labApprovals = ComputerLabScheduleApproval::with(['academicTerm.schoolYear', 'submitter:id,name'])
                ->where('status', 'pending_approval')->latest()->get()
                ->map(fn ($approval) => $this->normaliseComputerLabSchedule($approval))->values()->all();
            $this->mergeOrAddTab($tabs, 'computer_lab_schedules', 'Computer Lab Schedules', $labApprovals);
        }

        // ── ACIDAA (Assistant CID Chief for Academic Affairs) ────────────────
        if ($isAcidaa) {
            $deletionRequests = ClassRecordAssessmentDeletionRequest::with([
                    'quarter.classRecord:id,subject_name,teacher_id,section_id',
                    'quarter.classRecord.teacher:id,name',
                    'quarter.classRecord.section:id,sectionname,levelid',
                    'requestedBy:id,name',
                ])
                ->where('status', 'pending')->latest()->get()
                ->map(fn ($r) => $this->normaliseAssessmentDeletionRequest($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'assessment_deletion_requests', 'Assessment Deletion Requests', $deletionRequests);
        }

        // ── Class record quarters: AUH / ACIDAA / CID Chief stages + unlock requests ──
        $classRecordApprovals = app(\App\Services\ClassRecord\QuarterApprovalService::class);
        $crQuery = ClassRecordQuarterApproval::open()
            ->with(['classRecord.section', 'classRecord.teacher:id,name', 'classRecord.coTeachers', 'requestedBy:id,name'])
            ->latest('id');
        if (! $isAdmin) {
            $crQuery->where(function ($w) use ($user, $isCidChief) {
                $w->where('auh_user_id', $user->id)->orWhere('acidaa_user_id', $user->id);
                if ($isCidChief) {
                    $w->orWhere('status', ClassRecordQuarterApproval::STATUS_AWAITING_CID);
                }
            });
        }
        $crMine = $crQuery->get()->filter(fn ($a) => $isAdmin || $classRecordApprovals->actingStage($a, $user) !== null);
        $this->addTab($tabs, 'class_record_quarters', 'Class Records for Check',
            $crMine->where('type', ClassRecordQuarterApproval::TYPE_SUBMISSION)
                ->map(fn ($a) => $this->normaliseClassRecordQuarter($a))->values()->all());
        $this->addTab($tabs, 'class_record_unlock_requests', 'Unlock Requests',
            $crMine->where('type', ClassRecordQuarterApproval::TYPE_UNLOCK)
                ->map(fn ($a) => $this->normaliseClassRecordQuarter($a))->values()->all());

        // ── Weekly Assessment Trackers: ACIDAA review, then CID Chief approval ──
        // The coordinator signs from the WAT page itself; only the two later stages land here.
        if ($isAcidaa || $isCidChief) {
            $watService = app(\App\Services\ClassRecord\WatReviewService::class);
            $watStatuses = array_values(array_filter([
                $isAcidaa ? WatReview::STATUS_COORDINATOR_REVIEWED : null,
                $isCidChief ? WatReview::STATUS_ACIDAA_REVIEWED : null,
            ]));
            $watItems = WatReview::whereIn('status', $watStatuses)
                ->with(['section:id,levelid,sectionname', 'coordinatorBy:id,name', 'acidaaBy:id,name'])
                ->orderBy('week_start')->orderBy('section_id')->get()
                ->filter(fn ($r) => $isAdmin || $watService->actingStage($r, $user) !== null)
                ->map(fn ($r) => $this->normaliseWatReview($r))->values()->all();
            $this->addTab($tabs, 'wat_reviews', 'Weekly Assessment Trackers', $watItems);
        }

        // ── Submission Rating Reports: ACIDAA reviews, then the CID Chief acknowledges ──
        if ($isAcidaa || $isCidChief) {
            $srService = app(\App\Services\SubmissionRating\SubmissionRatingReportService::class);
            $srStatuses = array_values(array_filter([
                $isAcidaa ? \App\Models\SubmissionRating\SubmissionRatingReport::STATUS_AWAITING_ACIDAA : null,
                $isCidChief ? \App\Models\SubmissionRating\SubmissionRatingReport::STATUS_AWAITING_CID : null,
            ]));
            $srItems = \App\Models\SubmissionRating\SubmissionRatingReport::whereIn('status', $srStatuses)
                ->with(['academicUnit:id,name,code', 'documentType:id,name', 'preparedBy:id,name', 'acidaaBy:id,name'])
                ->orderBy('prepared_at')->get()
                ->filter(fn ($r) => $isAdmin || $srService->actingStage($r, $user) !== null)
                ->map(fn ($r) => $this->normaliseSubmissionRatingReport($r))->values()->all();
            $this->addTab($tabs, 'submission_rating_reports', 'Submission Rating Reports', $srItems);
        }

        // ── Summary of ILA Compliance: CID Chief notes, then the Campus Director ──
        if ($isCidChief || $isOCD) {
            $ilaService = app(\App\Services\ClassRecord\IlaComplianceSummaryService::class);
            $ilaStatuses = array_values(array_filter([
                $isCidChief ? IlaComplianceSummary::STATUS_AWAITING_CID : null,
                $isOCD ? IlaComplianceSummary::STATUS_AWAITING_DIRECTOR : null,
            ]));
            $ilaItems = IlaComplianceSummary::whereIn('status', $ilaStatuses)
                ->with(['section:id,levelid,sectionname', 'preparedBy:id,name', 'cidBy:id,name'])
                ->orderBy('quarter')->orderBy('section_id')->get()
                ->filter(fn ($r) => $isAdmin || $ilaService->actingStage($r, $user) !== null)
                ->map(fn ($r) => $this->normaliseIlaComplianceSummary($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'ila_compliance_summaries', 'ILA Compliance Summaries', $ilaItems);
        }

        // ── ILA Monitoring Reports: Homeroom Coordinator → ACIDAA → CID Chief (by identity, so any user may hold the coordinator stage) ──
        $ilaReportService = app(\App\Services\ClassRecord\IlaMonitoringReportService::class);
        $ilaReportItems = IlaMonitoringReport::awaitingApproval()
            ->with(['classRecord.subject:id,name', 'preparedBy:id,name', 'coordinatorBy:id,name', 'acidaaBy:id,name'])
            ->orderBy('prepared_at')->get()
            ->filter(fn ($r) => $ilaReportService->actingStage($r, $user) !== null)
            ->map(fn ($r) => $this->normaliseIlaMonitoringReport($r))->values()->all();
        $ilaReportItems !== [] && $this->mergeOrAddTab($tabs, 'ila_monitoring_reports', 'ILA Monitoring Reports', $ilaReportItems);

        // ── Good Housekeeping Checklist: the SSD Chief conforms each submitted day (SWR-2026-0057) ──
        $hkService = app(\App\Services\ResidenceHall\HousekeepingChecklistService::class);
        if ($hkService->canReview($user)) {
            $hkItems = \App\Models\ResidenceHall\RhHousekeepingBatch::where('status', \App\Models\ResidenceHall\RhHousekeepingBatch::SUBMITTED)
                ->whereIn('residence_hall', $hkService->halls($user))
                ->where('submitted_by', '<>', $user->id)
                ->with('submitter:id,name')->orderBy('submitted_at')->get()
                ->map(fn ($b) => $this->normaliseHousekeepingBatch($b, $hkService))->values()->all();
            $hkItems !== [] && $this->mergeOrAddTab($tabs, 'rh_housekeeping_batches', 'Good Housekeeping Checklists', $hkItems);
        }

        // ── SCM packets: sign-off roles sign a checked packet (always the person's own role — admins sign none) ──
        $scmItems = $this->scmSignatureItems($user);
        $scmItems !== [] && $this->addTab($tabs, 'scm_packet_signatures', 'SCM Packets to Sign', $scmItems);

        // ── Alternative Learning Program: accreditation packages and activities waiting on this person ──
        foreach ($this->alpItems($user) as $type => [$label, $items]) {
            $this->addTab($tabs, $type, $label, $items);
        }

        // ── Work Substitution Plans: the teacher's supervisor (admins see all) ──
        $wspItems = WorkSubstitutionPlan::with(['teacher:id,name', 'periods.substitute:id,name'])
            ->where('status', WorkSubstitutionPlan::STATUS_SUBMITTED)
            ->when(! $isAdmin, fn ($q) => $q->where('approver_user_id', $user->id))
            ->oldest('submitted_at')->get()
            ->map(fn ($r) => $this->normaliseWorkSubstitutionPlan($r))->values()->all();
        $this->addTab($tabs, 'work_substitution_plans', 'Work Substitution Plans', $wspItems);

        // ── Delegation of Authority: accepted requests wait for an Administrator's review (decided on the review page) ──
        if ($isAdmin) {
            $doaItems = \App\Models\DelegationRequest::where('status', \App\Models\DelegationRequest::STATUS_PENDING_REVIEW)
                ->with(['delegator:id,name', 'delegate:id,name'])->oldest('created_at')->get()
                ->map(fn ($r) => $this->normaliseDelegationRequest($r))->values()->all();
            $this->addTab($tabs, 'delegation_requests', 'Delegation Requests', $doaItems);
        }

        // ── HR Officer ────────────────────────────────────────────────────────
        if ($isHROfficer) {
            $laHR = LeaveApplication::with(['user:id,name', 'leaveType:id,name,code', 'academicUnitHead:id,name'])
                ->where('status', 'pending')->latest()->get()
                ->map(fn ($r) => $this->normaliseLeaveApplication($r))->values()->all();
            $this->mergeOrAddTab($tabs, 'leave_applications', 'Leave Applications', $laHR);
        }

        // ── Function requests: an employee asks to add/remove a Core/Support function on their IPCR ──
        $this->addFunctionRequestTab($tabs, $user);

        // ── Cancellation requests (leave / gate pass) ─────────────────────────
        $this->addCancellationTabs($tabs, $user);
        $this->addRecallTab($tabs, $user);

        if ($this->withDelegated) {
            $this->addDelegatedItems($tabs, $user);
        }

        // Return only tabs with items, re-indexed
        return array_values(array_filter($tabs, fn ($t) => $t['count'] > 0));
    }

    /**
     * Same designation-code lookup ClassRecordAssessmentController and
     * IPCRWorkflowService each use — whether $user currently holds the
     * ACIDAA (Assistant CID Chief for Academic Affairs) load assignment
     * for the current school year.
     */
    private function holdsAcidaaDesignation(User $user): bool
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
     * Whether $user currently heads an active Academic Unit for the current
     * school year. There is no dedicated "AUH" RBAC role — headship is
     * derived purely from academic_units.head_user_id, the same source
     * IPCRWorkflowService::leaveRecommenderFor() uses to resolve each
     * applicant's specific recommender. This must stay in sync with that
     * resolution logic so the inbox tab appears for exactly the users who
     * are actually authorized to act (see LeaveApplicationController::approve()).
     */
    private function holdsAcademicUnitHeadship(User $user): bool
    {
        return AcademicUnit::active()
            ->where('head_user_id', $user->id)
            ->whereHas('schoolYear', fn ($q) => $q->where('is_current', true))
            ->exists();
    }

    // ── Tab helpers ───────────────────────────────────────────────────────────

    /**
     * Items waiting on approvers whose authority this person holds under an in-force Special Order delegation,
     * for the flow types that honour delegation. Each delegator is run through the same stage rules (never
     * transitive: that pass lists no delegated items), items are tagged, and the delegate's own requests and
     * items they already see by own authority are left out.
     */
    private function addDelegatedItems(array &$tabs, User $user): void
    {
        $authority = app(\App\Services\Delegation\ApprovalAuthority::class);
        $honoured = (array) config('delegation.honoured_types', []);
        if ($honoured === []) {
            return;
        }

        foreach ($authority->actingForIds($user) as $delegatorId) {
            $delegator = User::find($delegatorId);
            $delegation = \App\Models\AccessDelegation::inForce()->approvals()
                ->where('delegate_id', $user->id)->where('delegator_id', $delegatorId)->first();
            if (! $delegator || ! $delegation) {
                continue;
            }

            foreach ((new self($delegator, false, false))->getPendingItems() as $tab) {
                if (! in_array($tab['type'], $honoured, true)) {
                    continue;
                }
                $have = collect($tabs[$tab['type']]['items'] ?? [])->pluck('id')->all();
                $items = collect($tab['items'])
                    ->reject(fn ($i) => in_array($i['id'], $have, true) || ($i['requester_name'] ?? null) === $user->name)
                    ->map(fn ($i) => $i + ['delegated_for' => ['id' => $delegator->id, 'name' => $delegator->name, 'so_number' => $delegation->so_number, 'delegation_id' => $delegation->id]])
                    ->values()->all();
                $items !== [] && $this->addTab($tabs, $tab['type'], $tab['label'], $items);
            }
        }
    }

    /** Pending function requests this person may decide (their rater or a head in scope; never the employee). */
    private function addFunctionRequestTab(array &$tabs, User $user): void
    {
        $service = app(\App\Services\EmployeeFunctionRequestService::class);
        $items = \App\Models\EmployeeFunctionRequest::pending()->with(['employee:id,name', 'ipcr.period', 'employeeFunction'])
            ->oldest('id')->get()
            ->filter(fn ($r) => $service->canDecide($user, $r))
            ->map(fn ($r) => $this->normaliseFunctionRequest($r, $service))->values()->all();

        $this->addTab($tabs, 'employee_function_requests', 'Function Requests', $items);
    }

    private function normaliseFunctionRequest(\App\Models\EmployeeFunctionRequest $r, \App\Services\EmployeeFunctionRequestService $service): array
    {
        $isAdd = $r->action === \App\Models\EmployeeFunctionRequest::ACTION_ADD;
        $planIds = $r->work_distribution_plan_ids ?? [];
        $plans = \App\Models\WorkDistributionPlan::whereIn('id', $planIds)->get(['id', 'success_indicator'])
            ->map(fn ($p) => ['id' => $p->id, 'success_indicator' => $p->success_indicator])->all();
        $preview = $service->preview($r);
        $type = ucfirst((string) $r->function_type);

        return [
            'id' => $r->id,
            'type' => 'employee_function_requests',
            'details' => InboxDetails::rows(['Request' => ($isAdd ? 'Add ' : 'Remove ').$type.' function', 'Function' => $r->label, 'Period' => $r->ipcr?->period?->label]),
            'scheduled_at' => null,
            'reference_no' => "#{$r->id}",
            'requester_name' => $r->employee?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => ($isAdd ? 'Add' : 'Remove')." \"{$r->label}\" ({$type})",
            'view_url' => $r->ipcr_v2_id ? route('employee-ipcr-v2.show', $r->ipcr_v2_id) : null,
            'ipcr_v2_id' => $r->ipcr_v2_id,
            'extra' => ['plans' => $plans, 'preview' => $preview, 'is_add' => $isAdd],
            'sections' => [
                ['title' => 'Function', 'fields' => array_values(array_filter([
                    ['label' => 'Request', 'value' => ($isAdd ? 'Add a ' : 'Remove a ').$type.' function'],
                    ['label' => 'Function', 'value' => $r->label],
                    $isAdd ? ['label' => 'Success indicator(s)', 'value' => collect($plans)->pluck('success_indicator')->filter()->implode("\n") ?: '—', 'full' => true] : null,
                    ['label' => 'Why', 'value' => $r->reason, 'full' => true],
                ]))],
            ],
        ];
    }

    private function addTab(array &$tabs, string $type, string $label, array $items): void
    {
        if (! isset($tabs[$type])) {
            $tabs[$type] = ['type' => $type, 'label' => $label, 'count' => 0, 'items' => []];
        }
        $tabs[$type]['items'] = array_merge($tabs[$type]['items'], $items);
        $tabs[$type]['count'] = count($tabs[$type]['items']);
    }

    private function mergeOrAddTab(array &$tabs, string $type, string $label, array $items): void
    {
        $this->addTab($tabs, $type, $label, $items);
    }

    /**
     * Leave / gate pass cancellation requests waiting for a decision. A Division Chief sees their own
     * division's requests (never their own); an Administrator sees all and can approve or decline; HR holding
     * the module's force-cancel permission sees all but can only "Cancel now" — declining stays with the chief.
     */
    private function addCancellationTabs(array &$tabs, User $user): void
    {
        $chiefDivisionIds = Division::where('division_chief_id', $user->id)->pluck('id')->all();
        $isSuperAdmin = $user->isSuperAdmin() && ! $this->personal;

        // The Campus Director decides leave forwarded to him or approved, and gate passes that went through him.
        $isOcd = OcdCancellationScope::isOcd($user);

        $forceLeave = $this->holds('hr.leave.cancel.force');
        if ($forceLeave || $chiefDivisionIds || $isOcd) {
            $query = LeaveApplication::with(['user:id,name,division_id', 'leaveType:id,name,code'])
                ->where('cancellation_status', 'pending')
                ->whereIn('status', ['pending', 'hr_verified', 'auh_verified', 'forwarded', 'approved'])
                ->where('user_id', '<>', $user->id);
            if (! $forceLeave) {
                $query->where(function ($w) use ($chiefDivisionIds, $isOcd) {
                    if ($chiefDivisionIds) {
                        $w->orWhereHas('user', fn ($q) => $q->whereIn('division_id', $chiefDivisionIds));
                    }
                    if ($isOcd) {
                        $w->orWhereIn('status', OcdCancellationScope::LEAVE_STATUSES);
                    }
                });
            }

            $items = $query->oldest('cancellation_requested_at')->get()
                ->map(fn ($r) => $this->normaliseLeaveCancellation(
                    $r,
                    $isSuperAdmin || in_array($r->user?->division_id, $chiefDivisionIds, true)
                        || ($forceLeave && $r->user?->hasRole('OCD'))
                        || ($isOcd && OcdCancellationScope::leaveStatusInScope($r->status)),
                ))->values()->all();
            $this->addTab($tabs, 'leave_cancellations', 'Leave Cancellations', $items);
        }

        $forceGate = $this->holds('hr.gatepass.cancel.force');
        if ($forceGate || $chiefDivisionIds || $isOcd) {
            $query = DB::table('gatepass')
                ->join('users', DB::raw('CAST(users.badge_id AS CHAR)'), '=', DB::raw('CAST(gatepass.badgeNumber AS CHAR)'))
                ->select('gatepass.*', 'users.name as requester_name', 'users.position as requester_position', 'users.division_id')
                ->where('gatepass.cancellation_status', 'pending')
                ->whereNotIn('gatepass.status', ['Unit Head Declined', 'Division Declined', 'OCD Declined', 'Cancelled'])
                ->where('users.id', '<>', $user->id);
            if (! $forceGate) {
                $query->where(function ($w) use ($chiefDivisionIds, $isOcd) {
                    if ($chiefDivisionIds) {
                        $w->orWhereIn('users.division_id', $chiefDivisionIds);
                    }
                    if ($isOcd) {
                        $w->orWhereIn('gatepass.status', OcdCancellationScope::GATE_PASS_STATUSES);
                    }
                });
            }

            $items = $query->oldest('gatepass.cancellation_requested_at')->get()
                ->map(fn ($r) => $this->normaliseGatePassCancellation(
                    $r,
                    $isSuperAdmin || in_array($r->division_id, $chiefDivisionIds)
                        || ($isOcd && OcdCancellationScope::gatePassStatusInScope($r->status)),
                ))->values()->all();
            $this->addTab($tabs, 'gate_pass_cancellations', 'Gate Pass Cancellations', $items);
        }
    }

    // ── Normalisers ───────────────────────────────────────────────────────────

    /** Leave recalls recommended by a Division Chief wait here for the Campus Director (an Administrator sees them too). */
    private function addRecallTab(array &$tabs, User $user): void
    {
        $isOcd = OcdCancellationScope::isOcd($user);
        if (! $isOcd && ! ($user->isSuperAdmin() && ! $this->personal)) {
            return;
        }

        $items = \App\Models\HR\LeaveRecall::with(['leaveApplication.user:id,name', 'leaveApplication.leaveType:id,name,code', 'recommendedBy:id,name'])
            ->where('status', \App\Models\HR\LeaveRecall::STATUS_RECOMMENDED)
            ->whereHas('leaveApplication', fn ($q) => $q->where('user_id', '<>', $user->id))
            ->oldest('recommended_at')->get()
            ->map(fn ($r) => $this->normaliseLeaveRecall($r))->values()->all();
        $this->addTab($tabs, 'leave_recalls', 'Leave Recalls', $items);
    }

    private function normaliseLeaveRecall(\App\Models\HR\LeaveRecall $r): array
    {
        $leave = $r->leaveApplication;
        $leaveName = $leave?->leaveType?->name ?? 'Leave';
        $dates = InboxDetails::dates((array) $r->dates);

        return [
            'id' => $r->id,
            'type' => 'leave_recalls',
            'details' => InboxDetails::rows(['Recalled dates' => $dates, 'Days' => (float) $r->days, 'Recommended by' => $r->recommendedBy?->name]),
            'scheduled_at' => InboxDetails::ymd(collect((array) $r->dates)->min()),
            'reference_no' => $r->recall_no,
            'requester_name' => $leave?->user?->name ?? '—',
            'filed_at' => $r->recommended_at ? Carbon::parse($r->recommended_at)->toISOString() : null,
            'status' => 'Recall recommended',
            'summary' => $leaveName.' — recall '.count((array) $r->dates).' date(s) · '.$r->exigency,
            'approve_label' => 'Approve recall',
            'can_decline' => true,
            'view_url' => $leave ? route('hr.leave.show', $leave->id) : null,
            'sections' => [
                [
                    'title' => 'Recall for Exigency of Service',
                    'fields' => [
                        ['label' => 'Exigency of service', 'value' => $r->exigency, 'full' => true],
                        ['label' => 'Dates to recall', 'value' => collect((array) $r->dates)->map(fn ($d) => Carbon::parse($d)->format('M d, Y'))->implode(', '), 'full' => true],
                        ['label' => 'Recommended by', 'value' => $r->recommendedBy?->name ?? '—'],
                        ['label' => 'Recommended at', 'value' => $r->recommended_at ? Carbon::parse($r->recommended_at)->format('M d, Y h:i A') : '—'],
                    ],
                ],
                [
                    'title' => 'Leave Details',
                    'fields' => [
                        ['label' => 'Employee', 'value' => $leave?->user?->name ?? '—'],
                        ['label' => 'Leave Type', 'value' => $leaveName],
                        ['label' => 'Leave dates', 'value' => $leave ? (InboxDetails::dates($leave->leaveDates()) ?: '—') : '—'],
                        ['label' => 'Days Applied', 'value' => $leave?->days_applied ?? '—'],
                    ],
                ],
            ],
        ];
    }

    private function normaliseLeaveCancellation(LeaveApplication $r, bool $canDecide): array
    {
        $requestedAt = $r->cancellation_requested_at ? Carbon::parse($r->cancellation_requested_at)->toISOString() : null;
        $leaveName = $r->leaveType?->name ?? 'Leave';

        return [
            'id' => $r->id,
            'type' => 'leave_cancellations',
            'details' => InboxDetails::rows(['Leave dates' => (is_array($r->dates) ? InboxDetails::dates($r->dates) : null) ?? InboxDetails::range($r->date_from, $r->date_to),
                'Cancelling' => $r->cancellation_dates ? InboxDetails::dates($r->cancellation_dates) : 'Whole application', 'Days' => $r->days_applied === null ? null : (float) $r->days_applied]),
            'scheduled_at' => InboxDetails::ymd(collect($r->cancellation_dates ?: [$r->date_from])->min()),
            'reference_no' => $r->control_no ?? "#{$r->id}",
            'requester_name' => $r->user?->name ?? '—',
            'filed_at' => $requestedAt,
            'status' => 'Cancellation requested',
            'summary' => $leaveName.' — '.($r->days_applied ?? '?').' day(s)'
                .($r->cancellation_dates ? ' · cancel '.count($r->cancellation_dates).' date(s) only' : '')
                .($r->cancellation_reason ? ' · '.$r->cancellation_reason : ''),
            'approve_label' => $canDecide ? 'Approve cancellation' : 'Cancel now',
            'can_decline' => $canDecide,
            'partial_cancellation' => ! empty($r->cancellation_dates),
            'view_url' => route('hr.leave.show', $r->id),
            'sections' => [
                [
                    'title' => 'Cancellation Request',
                    'fields' => [
                        ['label' => 'Reason', 'value' => $r->cancellation_reason ?: '—', 'full' => true],
                        ['label' => 'Dates to cancel', 'full' => true, 'value' => $r->cancellation_dates
                            ? collect($r->cancellation_dates)->map(fn ($d) => Carbon::parse($d)->format('M d, Y'))->implode(', ').' — only these dates; the rest of the leave stays'
                            : 'Whole application'],
                        ['label' => 'Requested At', 'value' => $r->cancellation_requested_at ? Carbon::parse($r->cancellation_requested_at)->format('M d, Y h:i A') : '—'],
                        ['label' => 'Leave Status', 'value' => $r->status],
                    ],
                ],
                [
                    'title' => 'Leave Details',
                    'fields' => [
                        ['label' => 'Control No.', 'value' => $r->control_no ?? '—'],
                        ['label' => 'Leave Type', 'value' => $leaveName],
                        ['label' => 'Date From', 'value' => $r->date_from?->format('M d, Y') ?? '—'],
                        ['label' => 'Date To', 'value' => $r->date_to?->format('M d, Y') ?? '—'],
                        ['label' => 'Days Applied', 'value' => $r->days_applied ?? '—'],
                    ],
                ],
            ],
        ];
    }

    private function normaliseGatePassCancellation(object $r, bool $canDecide): array
    {
        $requestedAt = $r->cancellation_requested_at ?? null;

        return [
            'id' => $r->id,
            'type' => 'gate_pass_cancellations',
            'details' => InboxDetails::rows(['Date' => InboxDetails::date($r->gatepass_date ?? null), 'Destination' => $r->destination ?? null]),
            'scheduled_at' => GatePassPresenter::parseDate($r->gatepass_date ?? null)?->toDateString(),
            'reference_no' => $r->controlno ?? "#{$r->id}",
            'requester_name' => $r->requester_name ?? '—',
            'filed_at' => $requestedAt ? Carbon::parse($requestedAt)->toISOString() : null,
            'status' => 'Cancellation requested',
            'summary' => ($r->purpose ?? 'Gate pass').(($r->cancellation_reason ?? null) ? ' · '.$r->cancellation_reason : ''),
            'approve_label' => $canDecide ? 'Approve cancellation' : 'Cancel now',
            'can_decline' => $canDecide,
            'sections' => [
                [
                    'title' => 'Cancellation Request',
                    'fields' => [
                        ['label' => 'Reason', 'value' => ($r->cancellation_reason ?? null) ?: '—', 'full' => true],
                        ['label' => 'Requested At', 'value' => $requestedAt ? Carbon::parse($requestedAt)->format('M d, Y h:i A') : '—'],
                        ['label' => 'Gate Pass Status', 'value' => $r->status],
                    ],
                ],
                [
                    'title' => 'Gate Pass Details',
                    'fields' => [
                        ['label' => 'Control No.', 'value' => $r->controlno ?? '—'],
                        ['label' => 'Purpose', 'value' => $r->purpose ?? '—', 'full' => true],
                        ['label' => 'Destination', 'value' => $r->destination ?? '—', 'full' => true],
                        ['label' => 'Gate Pass Date', 'value' => GatePassPresenter::parseDate($r->gatepass_date ?? null)?->format('D, M j, Y') ?? ($r->gatepass_date ?: '—')],
                    ],
                ],
            ],
        ];
    }

    private function normaliseITJobRequest(ITJobRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => 'it_job_requests',
            'details' => InboxDetails::rows(['Event date' => InboxDetails::date($r->event_date), 'Category' => $r->category]),
            'scheduled_at' => InboxDetails::ymd($r->event_date),
            'reference_no' => $r->itjr_no ?? "#{$r->id}",
            'requester_name' => $r->user?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => $r->title ?? $r->category ?? '—',
            'sections' => [
                [
                    'title' => 'Request Information',
                    'fields' => [
                        ['label' => 'ITJR No.',      'value' => $r->itjr_no ?? '—'],
                        ['label' => 'Category',      'value' => $r->category ?? '—'],
                        ['label' => 'Title',         'value' => $r->title ?? '—'],
                        ['label' => 'Event Date',    'value' => $r->event_date?->format('M d, Y') ?? '—'],
                        ['label' => 'Status',        'value' => $r->status],
                        ['label' => 'Filed At',      'value' => $r->created_at?->format('M d, Y h:i A')],
                    ],
                ],
                [
                    'title' => 'Description',
                    'fields' => [
                        ['label' => 'Description', 'value' => $r->description ?? '—', 'full' => true],
                    ],
                ],
                [
                    'title' => 'Assignment',
                    'fields' => [
                        ['label' => 'Assigned To',     'value' => $r->assignedTo?->name ?? '—'],
                        ['label' => 'Division Chief',  'value' => $r->divisionChief?->name ?? '—'],
                        ['label' => 'MIS Assessment',  'value' => $r->mis_assessment ?? '—', 'full' => true],
                        ['label' => 'Recommendation',  'value' => $r->recommendation ?? '—', 'full' => true],
                    ],
                ],
            ],
        ];
    }

    private function normalisePms(PMS $r): array
    {
        return [
            'id' => $r->id,
            'type' => 'pms_schedules',
            'details' => InboxDetails::rows(['Office/Area' => $r->office_area, 'Frequency' => $r->frequency, 'School year' => $r->school_year]),
            'scheduled_at' => null,
            'reference_no' => "PMS-{$r->id}",
            'requester_name' => $r->createdBy?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => 'Pending OCD Approval',
            'summary' => $r->title ?? '—',
            'sections' => [
                [
                    'title' => 'Schedule Details',
                    'fields' => [
                        ['label' => 'Title',       'value' => $r->title ?? '—'],
                        ['label' => 'Office/Area', 'value' => $r->office_area ?? '—'],
                        ['label' => 'School Year', 'value' => $r->school_year ?? '—'],
                        ['label' => 'Frequency',   'value' => $r->frequency ?? '—'],
                        ['label' => 'Remarks',     'value' => $r->remarks ?? '—', 'full' => true],
                        ['label' => 'Filed At',    'value' => $r->created_at?->format('M d, Y h:i A')],
                    ],
                ],
            ],
        ];
    }

    private function normaliseClassSchedule(ClassScheduleApprovalBatch $batch): array
    {
        $isAmendment = $batch->approval_type === 'swap_amendment';

        return [
            'id' => $batch->id,
            'type' => 'class_schedules',
            'details' => InboxDetails::rows(['Term' => $batch->academicTerm?->full_label, 'Entries' => count($batch->schedule_snapshot ?? [])]),
            'scheduled_at' => null,
            'reference_no' => "SCHEDULE-{$batch->id}",
            'requester_name' => $batch->submitter?->name ?? 'CID Chief',
            'filed_at' => $batch->submitted_at?->toISOString(),
            'status' => 'Pending OCD Approval',
            'summary' => ($isAmendment ? 'Schedule Swap Amendment - ' : '').($batch->academicTerm?->full_label ?? 'Class Schedule'),
            'view_url' => route('faculty-loading.schedules.index', ['term_id' => $batch->academic_term_id]),
            'sections' => [[
                'title' => $isAmendment ? 'Schedule Swap Amendment' : 'Schedule Submission',
                'fields' => [
                    ['label' => 'Submission Type', 'value' => $isAmendment ? 'Faculty Schedule Swap Amendment' : 'Complete Class Schedule', 'full' => true],
                    ['label' => 'Academic Term', 'value' => $batch->academicTerm?->full_label ?? '—', 'full' => true],
                    ['label' => 'Submitted By', 'value' => $batch->submitter?->name ?? '—'],
                    ['label' => 'Schedule Entries', 'value' => count($batch->schedule_snapshot ?? [])],
                    ['label' => 'Changed Entries', 'value' => $isAmendment ? count($batch->change_set ?? []) : '—'],
                    ['label' => 'Submitted At', 'value' => $batch->submitted_at?->format('M d, Y h:i A') ?? '—'],
                ],
            ]],
        ];
    }

    private function normaliseComputerLabSchedule(ComputerLabScheduleApproval $approval): array
    {
        return [
            'id' => $approval->id,
            'type' => 'computer_lab_schedules',
            'details' => InboxDetails::rows(['Term' => $approval->academicTerm?->full_label, 'Entries' => count($approval->schedule_snapshot ?? [])]),
            'scheduled_at' => null,
            'reference_no' => "COMLAB-{$approval->id}",
            'requester_name' => $approval->submitter?->name ?? 'Science Research Assistant',
            'filed_at' => $approval->submitted_at?->toISOString(),
            'status' => 'Pending CID Chief Approval',
            'summary' => 'Computer Laboratory Schedule - '.($approval->academicTerm?->full_label ?? ''),
            'view_url' => route('computer-labs.index', ['term_id' => $approval->academic_term_id]),
            'sections' => [[
                'title' => 'Computer Laboratory Schedule Submission',
                'fields' => [
                    ['label' => 'Academic Term', 'value' => $approval->academicTerm?->full_label ?? '—', 'full' => true],
                    ['label' => 'Prepared By', 'value' => $approval->submitter?->name ?? '—'],
                    ['label' => 'Booking Entries', 'value' => count($approval->schedule_snapshot ?? [])],
                    ['label' => 'Submitted At', 'value' => $approval->submitted_at?->format('M d, Y h:i A') ?? '—'],
                ],
            ]],
        ];
    }

    private function normaliseVehicleRequest(VehicleRequest $r): array
    {
        $multipleDates = $r->date_needed_multiple
            ? implode(', ', array_map(fn ($d) => Carbon::parse($d)->format('M d, Y'), $r->date_needed_multiple))
            : null;

        return [
            'id' => $r->id,
            'type' => 'vehicle_requests',
            'details' => InboxDetails::rows(['Travel date' => $r->date_needed_multiple ? InboxDetails::dates($r->date_needed_multiple) : InboxDetails::date($r->date_needed),
                'Departure / ETA' => implode(' / ', array_filter([InboxDetails::time($r->time_of_departure), InboxDetails::time($r->eta)])), 'Destination' => $r->destination, 'Passengers' => is_array($r->passengers) ? count($r->passengers) : $r->passengers]),
            'scheduled_at' => InboxDetails::ymd($r->date_needed_multiple ? collect($r->date_needed_multiple)->min() : $r->date_needed),
            'reference_no' => "#{$r->id}",
            'requester_name' => $r->requester?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => $r->purpose ?? '—',
            'cancellation_requested' => ($r->cancellation_status ?? null) === 'pending',
            'sections' => [
                [
                    'title' => 'Trip Details',
                    'fields' => [
                        ['label' => 'Purpose',           'value' => $r->purpose ?? '—', 'full' => true],
                        ['label' => 'Destination',       'value' => $r->destination ?? '—', 'full' => true],
                        ['label' => 'Date Needed',       'value' => $r->date_needed?->format('M d, Y') ?? '—'],
                        ['label' => 'Multiple Dates',    'value' => $multipleDates ?? '—'],
                        ['label' => 'Time of Departure', 'value' => $r->time_of_departure ?? '—'],
                        ['label' => 'ETA',               'value' => $r->eta ?? '—'],
                    ],
                ],
                [
                    'title' => 'Vehicle & Passengers',
                    'fields' => [
                        ['label' => 'Vehicle Type',    'value' => $r->vehicle_type ?? '—'],
                        ['label' => 'No. of Passengers', 'value' => $r->passengers ?? '—'],
                        ['label' => 'Division Chief',  'value' => $r->divisionChief?->name ?? '—'],
                        ['label' => 'Status',          'value' => $r->status],
                        ['label' => 'Filed At',        'value' => $r->created_at?->format('M d, Y h:i A')],
                    ],
                ],
            ],
        ];
    }

    private function normaliseFacilityRequest(FacilityRequest $r): array
    {
        // Resolve venue IDs to facility names
        $venueIds = is_array($r->venue) ? $r->venue : [];
        $venueNames = '—';
        if (! empty($venueIds)) {
            $names = Facility::whereIn('id', $venueIds)->pluck('name')->toArray();
            $venueNames = ! empty($names) ? implode(', ', $names) : implode(', ', array_map('strval', $venueIds));
        }

        // Build equipment list with quantities
        $equipment = [];
        if (is_array($r->equipment)) {
            $qtys = $r->equipment_quantities ?? [];
            foreach ($r->equipment as $i => $eq) {
                $qty = $qtys[$i] ?? null;
                $equipment[] = $qty ? "{$eq} (x{$qty})" : $eq;
            }
        }

        return [
            'id' => $r->id,
            'type' => 'facility_requests',
            'details' => InboxDetails::rows(['Event date' => InboxDetails::range($r->date_start, $r->date_end), 'Time' => InboxDetails::timeRange($r->time_start, $r->time_end),
                'Venue' => $venueNames, 'Participants' => $r->participants]),
            'scheduled_at' => InboxDetails::ymd($r->date_start),
            'reference_no' => $r->reference_no ?? "#{$r->id}",
            'requester_name' => $r->requester?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => $r->activity ?? $r->purpose ?? '—',
            'sections' => [
                [
                    'title' => 'Activity Details',
                    'fields' => [
                        ['label' => 'Activity',     'value' => $r->activity ?? '—',    'full' => true],
                        ['label' => 'Purpose',      'value' => $r->purpose ?? '—',     'full' => true],
                        ['label' => 'Nature',       'value' => $r->nature ?? '—'],
                        ['label' => 'Participants', 'value' => $r->participants ?? '—'],
                        ['label' => 'Male',         'value' => $r->male ?? '—'],
                        ['label' => 'Female',       'value' => $r->female ?? '—'],
                    ],
                ],
                [
                    'title' => 'Schedule & Venue',
                    'fields' => [
                        ['label' => 'Venue',       'value' => $venueNames,                                                                    'full' => true],
                        ['label' => 'Date Start',  'value' => $r->date_start ?? '—'],
                        ['label' => 'Date End',    'value' => $r->date_end ?? '—'],
                        ['label' => 'Time Start',  'value' => $r->time_start ? substr($r->time_start, 0, 5) : '—'],
                        ['label' => 'Time End',    'value' => $r->time_end ? substr($r->time_end, 0, 5) : '—'],
                        ['label' => 'Date Filed',  'value' => $r->date_filed ? Carbon::parse($r->date_filed)->format('M d, Y') : ($r->created_at?->format('M d, Y'))],
                        ['label' => 'Status',      'value' => $r->status],
                    ],
                ],
                [
                    'title' => 'Equipment & Others',
                    'fields' => [
                        ['label' => 'Equipment', 'value' => ! empty($equipment) ? implode(', ', $equipment) : '—', 'full' => true],
                        ['label' => 'Others',    'value' => $r->others ?? '—',  'full' => true],
                        ['label' => 'Remarks',   'value' => $r->remarks ?? '—', 'full' => true],
                    ],
                ],
            ],
        ];
    }

    private function normaliseWorkRequest(WorkRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => 'work_requests',
            'details' => InboxDetails::rows(['Location' => implode(', ', array_filter([$r->division?->name, $r->office?->name])), 'Priority' => $r->priority, 'Expected completion' => InboxDetails::date($r->expected_completion_date)]),
            'scheduled_at' => InboxDetails::ymd($r->expected_completion_date),
            'reference_no' => "#{$r->id}",
            'requester_name' => $r->requester?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => $r->issue ?? '—',
            'sections' => [
                [
                    'title' => 'Work Details',
                    'fields' => [
                        ['label' => 'Issue',       'value' => $r->issue ?? '—', 'full' => true],
                        ['label' => 'Category',    'value' => $r->category ?? '—'],
                        ['label' => 'Priority',    'value' => $r->priority ?? '—'],
                        ['label' => 'Description', 'value' => $r->description ?? '—', 'full' => true],
                    ],
                ],
                [
                    'title' => 'Location & Status',
                    'fields' => [
                        ['label' => 'Building/Division', 'value' => $r->division?->name ?? '—'],
                        ['label' => 'Office/Room',       'value' => $r->office?->name ?? '—'],
                        ['label' => 'Status',            'value' => $r->status],
                        ['label' => 'Filed At',          'value' => $r->created_at?->format('M d, Y h:i A')],
                        ['label' => 'Expected Completion', 'value' => $r->expected_completion_date ?? '—'],
                    ],
                ],
            ],
        ];
    }

    private function normaliseServiceRequest(ServiceRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => 'service_requests',
            'details' => InboxDetails::rows(['Date needed' => implode(' · ', array_filter([InboxDetails::date($r->date_needed), InboxDetails::time($r->time_needed)])), 'Copies' => $r->copies]),
            'scheduled_at' => InboxDetails::ymd($r->date_needed),
            'reference_no' => "#{$r->id}",
            'requester_name' => $r->requester?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => $r->service_type ?? '—',
            'sections' => [
                [
                    'title' => 'Service Details',
                    'fields' => [
                        ['label' => 'Service Type',    'value' => $r->service_type ?? '—'],
                        ['label' => 'Date Needed',     'value' => $r->date_needed ?? '—'],
                        ['label' => 'Time Needed',     'value' => $r->time_needed ?? '—'],
                        ['label' => 'Copies',          'value' => $r->copies ?? '—'],
                        ['label' => 'Sheets per Set',  'value' => $r->sheets_per_set ?? '—'],
                        ['label' => 'Status',          'value' => $r->status],
                        ['label' => 'Filed At',        'value' => $r->created_at?->format('M d, Y h:i A')],
                    ],
                ],
                [
                    'title' => 'Purpose & Details',
                    'fields' => [
                        ['label' => 'Purpose', 'value' => $r->purposes ?? '—', 'full' => true],
                        ['label' => 'Details', 'value' => $r->details ?? '—', 'full' => true],
                    ],
                ],
            ],
        ];
    }

    private function normaliseMessengerialRequest(MessengerialRequest $r): array
    {
        $deliveryMethods = is_array($r->delivery_methods) ? implode(', ', $r->delivery_methods) : ($r->delivery_methods ?? '—');
        $kinds = is_array($r->messengerial_kinds) ? implode(', ', $r->messengerial_kinds) : ($r->messengerial_kinds ?? '—');

        return [
            'id' => $r->id,
            'type' => 'messengerial_requests',
            'details' => InboxDetails::rows(['Destination' => $r->destination, 'Delivery' => $deliveryMethods, 'Consignee' => $r->consignee_name]),
            'scheduled_at' => null,
            'reference_no' => $r->reference_no ?? "#{$r->id}",
            'requester_name' => $r->requestor ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => $r->purpose ?? '—',
            'sections' => [
                [
                    'title' => 'Request Details',
                    'fields' => [
                        ['label' => 'Reference No.',    'value' => $r->reference_no ?? '—'],
                        ['label' => 'Purpose',          'value' => $r->purpose ?? '—', 'full' => true],
                        ['label' => 'Destination',      'value' => $r->destination ?? '—', 'full' => true],
                        ['label' => 'Delivery Method',  'value' => $deliveryMethods],
                        ['label' => 'Item Kind',        'value' => $kinds],
                        ['label' => 'Status',           'value' => $r->status],
                        ['label' => 'Filed At',         'value' => $r->created_at?->format('M d, Y h:i A')],
                    ],
                ],
                [
                    'title' => 'Consignee',
                    'fields' => [
                        ['label' => 'Name',    'value' => $r->consignee_name ?? '—'],
                        ['label' => 'Contact', 'value' => $r->consignee_contact ?? '—'],
                        ['label' => 'Email',   'value' => $r->consignee_email ?? '—'],
                    ],
                ],
            ],
        ];
    }

    /** Newest first; the signatures for every row load in one query so the approval timeline is free. */
    private function gatePassItems($query): array
    {
        $rows = $query->latest('gatepass.created_at')->get();
        $signatures = GatePassPresenter::signaturesFor($rows->pluck('id'));

        return $rows
            ->map(fn ($r) => $this->normaliseGatePass($r, $signatures->get($r->id, collect())))
            ->values()->all();
    }

    private function normaliseGatePass(object $r, ?\Illuminate\Support\Collection $signatures = null): array
    {
        $g = GatePassPresenter::present($r, $signatures);
        $dash = fn ($v) => $v ?: '—';

        return [
            'id' => $r->id,
            'type' => 'gate_passes',
            'details' => InboxDetails::rows(['Date' => $g['date_label'], 'Time' => implode(' – ', array_filter([$g['time_out_label'], $g['time_in_label']])), 'Destination' => $g['destination'], 'Type' => $g['type']]),
            'scheduled_at' => $g['date'],
            'reference_no' => $r->controlno ?? "#{$r->id}",
            'requester_name' => $r->requester_name ?? '—',
            'filed_at' => $g['filed_at'],
            'status' => $r->status,
            'summary' => $g['purpose'] ?? '—',
            // The date and time the employee will actually be out. Shown on its own line in the list and
            // as a highlighted strip in the drawer, so the approver never has to open a record to find it.
            'event_label' => $g['event_label'],
            'event_when' => $g['when'],
            'timeline' => $g['timeline'],
            'sections' => [
                [
                    'title' => 'Schedule',
                    'fields' => [
                        ['label' => 'Gate Pass Date', 'value' => $dash($g['date_label'])],
                        ['label' => 'Type', 'value' => $dash($g['type'])],
                        ['label' => 'Time Out', 'value' => $dash($g['time_out_label'])],
                        ['label' => 'Time In', 'value' => $dash($g['time_in_label'])],
                    ],
                ],
                [
                    'title' => 'Trip',
                    'fields' => [
                        ['label' => 'Destination', 'value' => $dash($g['destination']), 'full' => true],
                        ['label' => 'Purpose', 'value' => $dash($g['purpose']), 'full' => true],
                    ],
                ],
                [
                    'title' => 'Requestor',
                    'fields' => [
                        ['label' => 'Name', 'value' => $dash($g['requester_name'])],
                        ['label' => 'Position', 'value' => $dash($g['requester_position'])],
                        ['label' => 'Division', 'value' => $dash($g['division_name']), 'full' => true],
                    ],
                ],
                [
                    'title' => 'Filing',
                    'fields' => array_values(array_filter([
                        ['label' => 'Control No.', 'value' => $dash($g['controlno'])],
                        ['label' => 'Date Filed', 'value' => $dash($g['filed_label'])],
                        $g['dc_approved_label'] ? ['label' => 'Division Chief Approved', 'value' => $g['dc_approved_label'], 'full' => true] : null,
                    ])),
                ],
            ],
        ];
    }

    /**
     * A light list card. The quarter stats and signer timeline load on demand through
     * ApprovalInboxController::classRecordDetail() — computing them here would cost a dozen queries per
     * approval on every inbox visit and every sidebar badge refresh.
     */
    private function normaliseClassRecordQuarter(ClassRecordQuarterApproval $a): array
    {
        $svc = app(\App\Services\ClassRecord\QuarterApprovalService::class);
        $record = $a->classRecord;
        $section = $record?->section;
        $sectionLabel = $section ? "G-{$section->levelid} {$section->sectionname}" : ($record?->year_level_section ?? '—');
        $isUnlock = $a->type === ClassRecordQuarterApproval::TYPE_UNLOCK;
        $stageLabel = match ($a->status) {
            ClassRecordQuarterApproval::STATUS_AWAITING_AUH => 'Awaiting unit head check',
            ClassRecordQuarterApproval::STATUS_AWAITING_ACIDAA => 'Awaiting Assistant CID Chief for Academic Affairs',
            default => 'Awaiting CID Chief',
        };

        $sections = [[
            'title' => $isUnlock ? 'Unlock request' : 'Quarter submission',
            'fields' => array_values(array_filter([
                ['label' => 'Subject', 'value' => $record?->subject_name ?? '—'],
                ['label' => 'Section', 'value' => $sectionLabel],
                ['label' => 'Quarter', 'value' => 'Q'.$a->quarter.($a->cycle > 1 ? ' · submission '.$a->cycle : '')],
                ['label' => 'Teacher', 'value' => $record?->teacher?->name ?? '—'],
                ['label' => $isUnlock ? 'Requested by' : 'Submitted by', 'value' => $a->requestedBy?->name ?? '—'],
                ['label' => $isUnlock ? 'Requested at' : 'Submitted at', 'value' => $a->requested_at?->format('M d, Y h:i A')],
                $isUnlock ? ['label' => 'Reason', 'value' => $a->reason, 'full' => true] : null,
                $isUnlock && count($a->cascade_quarters ?? []) > 1
                    ? ['label' => 'Reopens together', 'value' => collect($a->cascade_quarters)->map(fn ($n) => "Q{$n}")->implode(', '), 'full' => true]
                    : null,
            ])),
        ]];

        return [
            'id' => $a->id,
            'type' => $isUnlock ? 'class_record_unlock_requests' : 'class_record_quarters',
            'details' => InboxDetails::rows(['Subject' => $record?->subject_name, 'Section' => $sectionLabel, 'Quarter' => 'Q'.$a->quarter, 'Teacher' => $record?->teacher?->name]),
            'scheduled_at' => null,
            'reference_no' => "CR-{$a->class_record_id} · Q{$a->quarter}",
            'requester_name' => $a->requestedBy?->name ?? '—',
            'filed_at' => $a->requested_at?->toISOString(),
            'status' => $stageLabel,
            'summary' => ($record?->subject_name ?? '—')." — {$sectionLabel} · Q{$a->quarter}",
            'view_url' => $record ? route('class-records.page.show', $record->id) : null,
            'detail_url' => route('approvals.class-record-detail', $a->id),
            'sections' => $sections,
            'overdue' => $svc->isOverdue($a),
        ];
    }

    /**
     * Light card for one signed-by-the-coordinator section-week. Stats, comments and the signature
     * stepper load on demand via ApprovalInboxController::watDetail().
     */
    private function normaliseWatReview(WatReview $r): array
    {
        $section = $r->section;
        $sectionLabel = $section ? "Grade {$section->levelid} {$section->sectionname}" : "Section #{$r->section_id}";
        $week = $r->week_start;
        $weekLabel = $week->format('M j').' – '.$week->copy()->addDays(4)->format('M j, Y');
        $isCid = $r->status === WatReview::STATUS_ACIDAA_REVIEWED;
        $since = $isCid ? ($r->acidaa_at ?? $r->coordinator_at) : $r->coordinator_at;

        return [
            'id' => $r->id,
            'type' => 'wat_reviews',
            'details' => InboxDetails::rows(['Week' => $weekLabel, 'Section' => $sectionLabel]),
            'scheduled_at' => $week->toDateString(),
            'reference_no' => "WAT · {$sectionLabel}",
            'requester_name' => ($r->coordinatorBy?->name) ?? '—',
            'filed_at' => $since?->toISOString(),
            'status' => $isCid ? 'Awaiting CID Chief approval' : 'Awaiting ACIDAA review',
            'summary' => "{$sectionLabel} · Week of {$weekLabel}",
            'view_url' => route('class-records.wat.print', ['section' => $r->section_id, 'week' => $week->toDateString()]),
            'detail_url' => route('approvals.wat-detail', $r->id),
            'overdue' => $isCid
                ? ($since !== null && $since->lt(now()->subDays(3)))
                : now()->greaterThan(WatReview::acidaaDeadline($week)),
            'wat' => [
                'section_label' => $sectionLabel,
                'week_start' => $week->toDateString(),
                'week_label' => $weekLabel,
                'stage' => $isCid ? 'cid' : 'acidaa',
                'coordinator' => $r->coordinatorBy?->name,
                'coordinator_at' => $r->coordinator_at?->toISOString(),
                'acidaa' => $r->acidaaBy?->name,
                'acidaa_at' => $r->acidaa_at?->toISOString(),
                'cycle' => (int) $r->cycle,
                'revision_no' => (int) $r->revision_no,
            ],
            'sections' => [[
                'title' => 'Weekly Assessment Tracker',
                'fields' => array_values(array_filter([
                    ['label' => 'Section', 'value' => $sectionLabel],
                    ['label' => 'Week', 'value' => $weekLabel],
                    ['label' => 'Consolidated by', 'value' => $r->coordinatorBy?->name ?? '—'],
                    ['label' => 'Signed at', 'value' => $r->coordinator_at?->format('M d, Y h:i A') ?? '—'],
                    $r->revision_no > 0 ? ['label' => 'Revision', 'value' => 'Revision '.$r->revision_no.' — regenerated after rescheduled assessments'] : ($r->cycle > 1 ? ['label' => 'Review round', 'value' => (string) $r->cycle] : null),
                ])),
            ]],
        ];
    }

    /**
     * SCM packets that wait on this user: a sign-off role they hold (checked packets) and/or their signature as a subject
     * teacher on the Summary of Grading Sheet (submitted or checked packets).
     */
    private function scmSignatureItems(User $user): array
    {
        $signing = app(\App\Services\SCM\ScmSigningService::class);        // one instance: office lookups are memoised across packets
        $signatory = $signing->isSignatory($user);
        $items = [];
        $packets = \App\Models\SCM\ScmPacket::with('section:id,levelid,sectionname')->whereIn('status', ['submitted', 'checked'])
            ->orderBy('submitted_at')->get();
        foreach ($packets as $packet) {
            $roles = $signatory ? $signing->rolesFor($user, $packet) : [];
            $teacher = $signing->teacherPending($user, $packet);
            if ($roles === [] && ! $teacher) {
                continue;
            }
            $label = 'Grade '.($packet->section?->levelid ?? '?').' '.($packet->section?->sectionname ?? "#{$packet->section_id}");
            $as = implode(', ', array_map(fn ($r) => ucwords(str_replace('_', ' ', $r)), $roles));
            $subjects = '';
            $lowCount = 0;
            if ($teacher) {
                $lowCount = collect($packet->snapshot['documents']['low_grade_report']['entries'] ?? [])
                    ->filter(fn ($en) => collect($en['teachers'] ?? [])->contains(fn ($t) => (int) ($t['id'] ?? 0) === (int) $user->id))->count();
                $mine = collect($packet->teacher_roster ?? [])->first(fn ($e) => (int) ($e['user_id'] ?? 0) === (int) $user->id);
                $subjects = implode(', ', $mine['subjects'] ?? []);
                $as = trim($as.($as !== '' ? ', ' : '').'Subject Teacher');
            }
            $filed = $roles !== [] ? $packet->checked_at : $packet->submitted_at;
            $by = $roles !== [] ? $packet->checked_by : $packet->submitted_by;
            $items[] = [
                'id' => $packet->id,
                'type' => 'scm_packet_signatures',
                'details' => InboxDetails::rows(['Section' => $label, 'Quarter' => 'Q'.$packet->quarter, 'Your subjects' => $subjects]),
                'scheduled_at' => null,
                'reference_no' => "SCM · {$label}",
                'requester_name' => $by ? (User::find($by)?->name ?? '—') : '—',
                'filed_at' => $filed?->toISOString(),
                'status' => "Waiting for your signature as {$as}",
                'approve_label' => $teacher && $roles === [] ? 'Sign grading sheet' : 'Sign packet',
                'summary' => $teacher && $roles === []
                    ? "{$label} · Q{$packet->quarter} Summary of Grading Sheet ({$subjects})".($lowCount ? " and {$lowCount} Report(s) on Low Grade" : '')
                    : "{$label} · Q{$packet->quarter} SCM packet",
                'view_url' => $teacher && $roles === []
                    ? route('scm.packets.pdf', [$packet->id, 'grading_sheet'])
                    : route('scm.packets.pdf', $packet->id),
                'overdue' => $filed !== null && $filed->lt(now()->subDays(3)),
                'sections' => [[
                    'title' => $teacher && $roles === [] ? 'Summary of Grading Sheet' : 'SCM packet',
                    'fields' => array_values(array_filter([
                        ['label' => 'Section', 'value' => $label],
                        ['label' => 'Quarter', 'value' => "Q{$packet->quarter}"],
                        ['label' => 'You sign as', 'value' => $as],
                        $teacher ? ['label' => 'Your subjects', 'value' => $subjects] : null,
                        $teacher ? ['label' => 'Your signature prints on', 'value' => 'The Summary of Grading Sheet'.($lowCount ? " and {$lowCount} Report(s) on Low Grade for your subjects" : '')] : null,
                    ])),
                ]],
            ];
        }

        return $items;
    }

    /**
     * ALP packages wait on the Coordinator (review), the DSA Chief (recommend) and the Campus Director (accredit);
     * submitted activities wait on holders of alp.approve. A person only sees the stage they really hold
     * (a superadmin sees all, except in print mode).
     *
     * @return array<string, array{0: string, 1: array}>
     */
    private function alpItems(User $user): array
    {
        $access = app(\App\Services\ALP\AlpAccessService::class);
        $bypass = ! $this->personal;
        $out = [];

        $statuses = ['pending_coordinator', 'reviewed', 'recommended'];
        if ($access->isDsaChief($user)) {
            array_push($statuses, 'accredited', 'closed'); // actingAction() keeps only those missing the signature
        }
        $cycles = \App\Models\ALP\AlpProgramCycle::with(['program:id,name,code', 'schoolYear:id,name', 'adviser:id,name'])
            ->whereIn('status', $statuses)
            ->orderBy('updated_at')->get()
            ->filter(fn ($c) => $access->actingAction($user, $c, $bypass) !== null)
            ->map(fn ($c) => $this->normaliseAlpCycle($c, $access->actingAction($user, $c, $bypass)))->values()->all();
        if ($cycles !== []) {
            $out['alp_cycles'] = ['ALP Accreditation', $cycles];
        }

        if ($this->holds('alp.approve') || (! $this->personal && $user->isSuperAdmin())) {
            $activities = \App\Models\ALP\AlpActivity::with(['cycle.program:id,name,code', 'cycle.schoolYear:id,name', 'preparer:id,name'])
                ->where('status', 'submitted')->oldest('updated_at')->get()
                ->map(fn ($a) => $this->normaliseAlpActivity($a))->values()->all();
            if ($activities !== []) {
                $out['alp_activities'] = ['ALP Activities', $activities];
            }
        }

        // Reports wait on one person at a time, in the order of their signature block (never on an administrator).
        $signing = app(\App\Services\ALP\AlpReportSigningService::class);
        $reports = \App\Models\ALP\AlpReport::with(['cycle.program:id,name,code', 'cycle.schoolYear:id,name', 'preparer:id,name'])
            ->where('status', 'submitted')->whereIn('report_type', array_keys(\App\Services\ALP\AlpReportSigningService::CHAINS))
            ->oldest('submitted_at')->get()
            ->filter(fn ($r) => $signing->canSign($r, $user))
            ->map(fn ($r) => $this->normaliseAlpReport($r, $signing->nextStage($r)))->values()->all();
        if ($reports !== []) {
            $out['alp_reports'] = ['ALP Reports', $reports];
        }

        // Certificates are approved as one batch per club.
        $certificates = app(\App\Services\ALP\AlpCertificateService::class);
        $batches = \App\Models\ALP\AlpProgramCycle::with(['program:id,name,code', 'adviser:id,name', 'coordinator:id,name'])
            ->whereIn('id', \App\Models\ALP\AlpCertificate::whereIn('status', ['pending_coordinator', 'pending_cid'])->select('alp_program_cycle_id'))
            ->get()->filter(fn ($c) => $certificates->canSign($c, $user))
            ->map(fn ($c) => $this->normaliseAlpCertificates($c, $certificates->stage($c)))->values()->all();
        if ($batches !== []) {
            $out['alp_certificates'] = ['ALP Certificates', $batches];
        }

        // Anecdotal reports the parent has signed wait for the CID Chief.
        if ((int) $certificates->cidChief()?->id === (int) $user->id) {
            $anecdotals = \App\Models\ALP\AlpAnecdotalReport::with(['membership.student', 'cycle.program:id,name,code', 'cycle.adviser:id,name'])
                ->where('status', 'awaiting_cid')->oldest('parent_signed_at')->get()
                ->map(fn ($r) => $this->normaliseAlpAnecdotal($r))->values()->all();
            if ($anecdotals !== []) {
                $out['alp_anecdotals'] = ['ALP Anecdotal Reports', $anecdotals];
            }
        }

        return $out;
    }

    private function normaliseAlpAnecdotal(\App\Models\ALP\AlpAnecdotalReport $r): array
    {
        $program = $r->cycle?->program?->name ?? 'ALP';
        $student = $r->membership?->student?->full_name ?? '—';

        return [
            'id' => $r->id,
            'type' => 'alp_anecdotals',
            'details' => InboxDetails::rows(['Scholar' => $student, 'Program' => $program, 'Quarter' => $r->quarter]),
            'scheduled_at' => null,
            'reference_no' => 'CID-16 · '.($r->cycle?->program?->code ?? $program),
            'requester_name' => $r->cycle?->adviser?->name ?? '—',
            'filed_at' => $r->parent_signed_at?->toISOString(),
            'status' => 'Awaiting CID Chief signature',
            'approve_label' => 'Note & sign',
            'takes_remarks' => true,
            'summary' => "Anecdotal report · {$student} · {$program}",
            'view_url' => route('alp.anecdotals.pdf', $r->id),
            'overdue' => $r->parent_signed_at !== null && $r->parent_signed_at->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'Anecdotal report',
                'fields' => [
                    ['label' => 'Scholar', 'value' => $student],
                    ['label' => 'Quarter', 'value' => $r->quarter],
                    ['label' => 'Signed by parent', 'value' => $r->parent_name],
                    ['label' => 'Report', 'value' => $r->narrative],
                ],
            ]],
        ];
    }

    private function normaliseAlpCertificates(\App\Models\ALP\AlpProgramCycle $c, string $stage): array
    {
        $rows = \App\Models\ALP\AlpCertificate::where('alp_program_cycle_id', $c->id)->where('status', 'pending_'.$stage)->orderBy('certificate_no')->get();
        $program = $c->program?->name ?? 'ALP';
        $filed = $rows->min('submitted_at');

        return [
            'id' => $c->id,
            'type' => 'alp_certificates',
            'details' => InboxDetails::rows(['Program' => $program, 'Certificates' => (string) $rows->count()]),
            'scheduled_at' => null,
            'reference_no' => 'ALP · '.($c->program?->code ?? $program),
            'requester_name' => $c->adviser?->name ?? '—',
            'filed_at' => $filed?->toISOString(),
            'stage_key' => $stage,
            'status' => 'Awaiting '.($stage === 'cid' ? 'CID Chief' : 'ALP Coordinator').' approval',
            'approve_label' => 'Approve & sign',
            'summary' => "{$rows->count()} completion certificate(s) · {$program}",
            'view_url' => route('alp.certificates.preview', $c->id),
            'overdue' => $filed !== null && $filed->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'Completion certificates',
                'fields' => $rows->map(fn ($r) => ['label' => $r->certificate_no, 'value' => trim($r->data['student_name'].' · '.$r->data['grade_section'], ' ·')])->all(),
            ]],
        ];
    }

    private function normaliseAlpReport(\App\Models\ALP\AlpReport $r, array $stage): array
    {
        $program = $r->cycle?->program?->name ?? 'ALP';
        $title = \App\Services\ALP\AlpReportSigningService::title($r);
        $subject = \App\Services\ALP\AlpReportSigningService::subject($r);
        $isForm = $r->isActivityForm();

        return [
            'id' => $r->id,
            'type' => 'alp_reports',
            'details' => InboxDetails::rows(['Program' => $program, ($isForm ? 'Activity' : 'Period') => $subject, 'Form no.' => $r->form_no]),
            'scheduled_at' => null,
            'reference_no' => $r->form_no ?: 'ALP · '.($r->cycle?->program?->code ?? $program),
            'requester_name' => $r->preparer?->name ?? '—',
            'filed_at' => $r->submitted_at?->toISOString(),
            'stage_key' => $stage['stage'],
            'status' => 'Awaiting '.$stage['label'].' signature',
            'approve_label' => 'Sign',
            'summary' => "{$title} · {$subject} · {$program}",
            'view_url' => $isForm ? route('alp.activity-forms.pdf', $r->id) : route('alp.reports.pdf', [$r->alp_program_cycle_id, $r->id]),
            'overdue' => $r->submitted_at !== null && $r->submitted_at->lt(now()->subDays(3)),
            'sections' => [[
                'title' => $isForm ? 'ALP '.strtolower($title) : 'ALP report',
                'fields' => array_values(array_filter([
                    ['label' => $isForm ? 'Form' : 'Report', 'value' => $title],
                    ['label' => $isForm ? 'Activity' : 'Period', 'value' => $subject],
                    $r->form_no ? ['label' => 'Form no.', 'value' => $r->form_no] : null,
                    ['label' => 'Program', 'value' => $program],
                    ['label' => 'You sign as', 'value' => $stage['label']],
                ])),
            ]],
        ];
    }

    private function normaliseAlpCycle(\App\Models\ALP\AlpProgramCycle $c, string $action): array
    {
        $since = match ($action) {
            'review' => $c->submitted_at,
            'recommend' => $c->reviewed_at,
            'late_recommend' => $c->accredited_at,
            default => $c->recommended_at,
        } ?? $c->updated_at;
        $program = $c->program?->name ?? 'ALP';
        $sy = $c->schoolYear?->name ?? '';

        return [
            'id' => $c->id,
            'type' => 'alp_cycles',
            'details' => InboxDetails::rows(['Program' => $program, 'School year' => $sy]),
            'scheduled_at' => null,
            'reference_no' => 'ALP · '.($c->program?->code ?? $program),
            'requester_name' => $c->adviser?->name ?? '—',
            'filed_at' => $since?->toISOString(),
            'status' => match ($action) {
                'review' => 'Awaiting Coordinator review',
                'recommend' => 'Awaiting DSA Chief recommendation',
                'late_recommend' => 'Accredited, your recommendation signature is missing',
                default => 'Awaiting Campus Director accreditation',
            },
            'approve_label' => match ($action) {
                'review' => 'Sign & review',
                'recommend' => 'Sign & recommend',
                'late_recommend' => 'Sign recommendation',
                default => 'Sign & accredit',
            },
            'summary' => trim("{$program} · {$sy} accreditation package"),
            'can_decline' => $action !== 'late_recommend',
            'view_url' => route('alp.cycles.show', $c->id),
            'overdue' => $since !== null && $since->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'ALP accreditation package',
                'fields' => [
                    ['label' => 'Program', 'value' => $program],
                    ['label' => 'School year', 'value' => $sy ?: '—'],
                    ['label' => 'Adviser', 'value' => $c->adviser?->name ?? '—'],
                    ['label' => 'You sign as', 'value' => match ($action) {
                        'review' => 'Noted by (ALP Coordinator)',
                        'recommend' => 'Recommended by (DSA Chief)',
                        default => 'Approved by (Campus Director)',
                    }],
                ],
            ]],
        ];
    }

    private function normaliseAlpActivity(\App\Models\ALP\AlpActivity $a): array
    {
        $cycle = $a->cycle;
        $program = $cycle?->program?->name ?? 'ALP';

        return [
            'id' => $a->id,
            'type' => 'alp_activities',
            'details' => InboxDetails::rows(['Dates' => InboxDetails::range($a->start_date, $a->end_date), 'Venue' => $a->venue, 'Risk' => $a->risk_level ? ucfirst($a->risk_level) : null]),
            'scheduled_at' => InboxDetails::ymd($a->start_date),
            'reference_no' => 'ALP · '.($cycle?->program?->code ?? $program),
            'requester_name' => $a->preparer?->name ?? '—',
            'filed_at' => $a->updated_at?->toISOString(),
            'status' => 'Awaiting approval',
            'approve_label' => 'Sign & approve',
            'summary' => "{$a->title} · {$program}",
            'view_url' => $cycle ? route('alp.cycles.show', $cycle->id) : null,
            'overdue' => $a->updated_at !== null && $a->updated_at->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'ALP activity',
                'fields' => array_values(array_filter([
                    ['label' => 'Activity', 'value' => $a->title],
                    ['label' => 'Program', 'value' => $program],
                    ['label' => 'Dates', 'value' => trim(($a->start_date ? Carbon::parse($a->start_date)->format('M d, Y') : '').' – '.($a->end_date ? Carbon::parse($a->end_date)->format('M d, Y') : ''), ' –')],
                    $a->venue ? ['label' => 'Venue', 'value' => $a->venue] : null,
                    $a->risk_level ? ['label' => 'Risk level', 'value' => ucfirst($a->risk_level)] : null,
                ])),
            ]],
        ];
    }

    private function normaliseIlaComplianceSummary(IlaComplianceSummary $r): array
    {
        $section = $r->section;
        $sectionLabel = $section ? "Grade {$section->levelid} {$section->sectionname}" : "Section #{$r->section_id}";
        $isDirector = $r->status === IlaComplianceSummary::STATUS_AWAITING_DIRECTOR;
        $since = $isDirector ? ($r->cid_at ?? $r->prepared_at) : $r->prepared_at;
        $totals = $r->snapshot['totals'] ?? [];

        return [
            'id' => $r->id,
            'type' => 'ila_compliance_summaries',
            'details' => InboxDetails::rows(['Section' => $sectionLabel, 'Quarter' => 'Q'.$r->quarter, 'Noncompliant' => $totals['noncompliant'] ?? null]),
            'scheduled_at' => null,
            'reference_no' => "ILA · {$sectionLabel}",
            'requester_name' => $r->preparedBy?->name ?? '—',
            'filed_at' => $since?->toISOString(),
            'status' => $isDirector ? 'Awaiting Campus Director' : 'Awaiting CID Chief',
            'summary' => "{$sectionLabel} · Q{$r->quarter} Summary of ILA Compliance",
            'view_url' => route('class-records.ila-summary.pdf', ['section' => $r->section_id, 'quarter' => $r->quarter]),
            'overdue' => $since !== null && $since->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'Summary of ILA Compliance',
                'fields' => array_values(array_filter([
                    ['label' => 'Section', 'value' => $sectionLabel],
                    ['label' => 'Quarter', 'value' => "Q{$r->quarter}"],
                    ['label' => 'Prepared by (ACIDAA)', 'value' => $r->preparedBy?->name ?? '—'],
                    ['label' => 'Signed at', 'value' => $r->prepared_at?->format('M d, Y h:i A') ?? '—'],
                    $isDirector ? ['label' => 'Noted by (CID Chief)', 'value' => $r->cidBy?->name ?? '—'] : null,
                    isset($totals['students']) ? ['label' => 'Scholars', 'value' => (string) $totals['students']] : null,
                    isset($totals['noncompliant']) ? ['label' => 'Noncompliant', 'value' => (string) $totals['noncompliant']] : null,
                    $r->cycle > 1 ? ['label' => 'Review round', 'value' => (string) $r->cycle] : null,
                ])),
            ]],
        ];
    }

    private function normaliseHousekeepingBatch(\App\Models\ResidenceHall\RhHousekeepingBatch $b, \App\Services\ResidenceHall\HousekeepingChecklistService $svc): array
    {
        $s    = $svc->summary($b);
        $day  = $b->batch_date->format('D, M j, Y');
        $hall = $b->residence_hall === 'BRH' ? 'Boys Residence Hall' : ($b->residence_hall === 'GRH' ? 'Girls Residence Hall' : $b->residence_hall);

        return [
            'id' => $b->id,
            'type' => 'rh_housekeeping_batches',
            'details' => InboxDetails::rows(['Hall' => $hall, 'Date' => $day, 'Rooms' => (string) $s['rooms'], 'Average' => (string) $s['average'], 'Needs improvement' => (string) $s['needs']]),
            'scheduled_at' => null,
            'reference_no' => "RHU · {$b->residence_hall} · {$day}",
            'requester_name' => $b->submitter?->name ?? '—',
            'filed_at' => $b->submitted_at?->toISOString(),
            'status' => $b->cycle > 1 ? 'Resubmitted — awaiting SSD Chief' : 'Awaiting SSD Chief',
            'summary' => "{$hall} · {$s['rooms']} rooms · average {$s['average']}" . ($s['needs'] ? " · {$s['needs']} need improvement" : ''),
            'view_url' => route('rh.housekeeping.review', ['hall' => $b->residence_hall, 'date' => $b->batch_date->toDateString()]),
            'overdue' => $b->submitted_at !== null && $b->submitted_at->lt(now()->subDay()),
            'sections' => [[
                'title' => 'Good Housekeeping Checklist (PSHS-00-F-RHU-05)',
                'fields' => array_values(array_filter([
                    ['label' => 'Residence hall', 'value' => $hall],
                    ['label' => 'Date', 'value' => $day],
                    ['label' => 'Rooms', 'value' => (string) $s['rooms']],
                    ['label' => 'Average of all rooms', 'value' => (string) $s['average']],
                    ['label' => 'Rooms needing improvement', 'value' => (string) $s['needs']],
                    ['label' => 'Inspected by (Dorm In-Charge)', 'value' => $b->inspected_by_name ?? '—'],
                    ['label' => 'Submitted by', 'value' => $b->submitter?->name ?? '—'],
                    ['label' => 'Submitted at', 'value' => $b->submitted_at?->format('M d, Y h:i A') ?? '—'],
                    $b->is_late ? ['label' => 'Timing', 'value' => 'Submitted outside 6:00–8:00 AM'] : null,
                    $b->cycle > 1 ? ['label' => 'Review round', 'value' => (string) $b->cycle] : null,
                ])),
            ]],
        ];
    }

    private function normaliseIlaMonitoringReport(IlaMonitoringReport $r): array
    {
        $record = $r->classRecord;
        $label = $record ? "{$record->subject_name} · {$record->year_level_section}" : "Class record #{$r->class_record_id}";
        [$status, $since] = match ($r->status) {
            IlaMonitoringReport::STATUS_AWAITING_ACIDAA => ['Awaiting ACIDAA', $r->coordinator_at],
            IlaMonitoringReport::STATUS_AWAITING_CID => ['Awaiting CID Chief', $r->acidaa_at],
            default => ['Awaiting Homeroom Coordinator', $r->prepared_at],
        };
        $since ??= $r->prepared_at;

        return [
            'id' => $r->id,
            'type' => 'ila_monitoring_reports',
            'details' => InboxDetails::rows(['Subject' => $record?->subject_name, 'Section' => $record?->year_level_section, 'Quarter' => 'Q'.$r->quarter]),
            'scheduled_at' => null,
            'reference_no' => "ILA · {$label}",
            'requester_name' => $r->preparedBy?->name ?? '—',
            'filed_at' => $since?->toISOString(),
            'status' => $status,
            'summary' => "{$label} · Q{$r->quarter} ILA Monitoring Report",
            'view_url' => route('class-records.ila.pdf', ['classRecord' => $r->class_record_id, 'q' => $r->quarter]),
            'overdue' => $since !== null && $since->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'ILA Monitoring Report',
                'fields' => array_values(array_filter([
                    ['label' => 'Subject', 'value' => $record?->subject_name ?? '—'],
                    ['label' => 'Section', 'value' => $record?->year_level_section ?? '—'],
                    ['label' => 'Quarter', 'value' => "Q{$r->quarter}"],
                    ['label' => 'Prepared by (Subject Teacher)', 'value' => $r->preparedBy?->name ?? '—'],
                    ['label' => 'Signed at', 'value' => $r->prepared_at?->format('M d, Y h:i A') ?? '—'],
                    $r->coordinatorBy ? ['label' => 'Monitored by (Homeroom Coordinator)', 'value' => $r->coordinatorBy->name] : null,
                    $r->acidaaBy ? ['label' => 'Reviewed by (ACIDAA)', 'value' => $r->acidaaBy->name] : null,
                    $r->cycle > 1 ? ['label' => 'Review round', 'value' => (string) $r->cycle] : null,
                ])),
            ]],
        ];
    }

    private function normaliseSubmissionRatingReport(\App\Models\SubmissionRating\SubmissionRatingReport $r): array
    {
        $isCid = $r->status === \App\Models\SubmissionRating\SubmissionRatingReport::STATUS_AWAITING_CID;
        $since = $isCid ? ($r->acidaa_at ?? $r->prepared_at) : $r->prepared_at;
        $data = $r->snapshot ?? [];
        $totals = $data['totals'] ?? [];
        $unit = $r->academicUnit?->name ?? 'Unit';
        $doc = $r->documentType?->name ?? 'Document';

        return [
            'id' => $r->id,
            'type' => 'submission_rating_reports',
            'details' => InboxDetails::rows(['Unit' => $unit, 'Document' => $doc, 'Quarter' => 'Q'.$r->quarter]),
            'scheduled_at' => null,
            'reference_no' => "Submission Rating · {$unit}",
            'requester_name' => $r->preparedBy?->name ?? '—',
            'filed_at' => $since?->toISOString(),
            'status' => $isCid ? 'Awaiting CID Chief' : 'Awaiting ACIDAA review',
            'summary' => "{$unit} · {$doc} · Q{$r->quarter}",
            'view_url' => route('submission-rating.pdf', $r->id),
            'overdue' => $since !== null && $since->lt(now()->subDays(3)),
            'sections' => [[
                'title' => 'Submission Rating Report',
                'fields' => array_values(array_filter([
                    ['label' => 'Academic Unit', 'value' => $unit],
                    ['label' => 'Document', 'value' => $doc],
                    ['label' => 'Quarter', 'value' => "Q{$r->quarter}"],
                    ['label' => 'Prepared by (Unit Head)', 'value' => $r->preparedBy?->name ?? '—'],
                    ['label' => 'Signed at', 'value' => $r->prepared_at?->format('M d, Y h:i A') ?? '—'],
                    $isCid ? ['label' => 'Reviewed by (ACIDAA)', 'value' => $r->acidaaBy?->name ?? 'Not routed through the ACIDAA'] : null,
                    isset($totals['entries']) ? ['label' => 'Submissions rated', 'value' => (string) $totals['entries']] : null,
                    isset($totals['avg_quality']) ? ['label' => 'Average Q / E / T', 'value' => ($totals['avg_quality'] ?? '—').' / '.($totals['avg_efficiency'] ?? '—').' / '.($totals['avg_timeliness'] ?? '—')] : null,
                    $r->missing_acknowledged ? ['label' => 'No submission from', 'value' => $r->missing_acknowledged] : null,
                    $r->cycle > 1 ? ['label' => 'Review round', 'value' => (string) $r->cycle] : null,
                ])),
            ]],
        ];
    }

    private function normaliseDelegationRequest(\App\Models\DelegationRequest $r): array
    {
        $period = $r->starts_on->format('M j, Y').' – '.$r->ends_on->format('M j, Y');

        return [
            'id' => $r->id,
            'type' => 'delegation_requests',
            'review_only' => true,
            'details' => InboxDetails::rows(['Acts for' => $r->delegator?->name, 'Delegate' => $r->delegate?->name, 'Period' => $period, 'Special Order' => $r->so_number]),
            'scheduled_at' => $r->starts_on->toDateString(),
            'reference_no' => $r->request_no,
            'requester_name' => $r->delegator?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => 'Awaiting Administrator review',
            'summary' => "{$r->delegate?->name} acts for {$r->delegator?->name} · {$period} · SO {$r->so_number}",
            'view_url' => route('delegation.requests.show', $r),
            'sections' => [[
                'title' => 'Delegation of authority',
                'fields' => [
                    ['label' => 'Approver', 'value' => $r->delegator?->name ?? '—'],
                    ['label' => 'Delegate', 'value' => $r->delegate?->name ?? '—'],
                    ['label' => 'Period', 'value' => $period],
                    ['label' => 'Special Order', 'value' => (string) $r->so_number],
                    ['label' => 'Reason', 'value' => $r->reason ?: '—', 'full' => true],
                ],
            ]],
        ];
    }

    private function normaliseWorkSubstitutionPlan(WorkSubstitutionPlan $r): array
    {
        $dates = $r->periods->pluck('date')->map(fn ($d) => $d->format('M j, Y'))->unique()->implode(', ');

        return [
            'id' => $r->id,
            'type' => 'work_substitution_plans',
            'details' => InboxDetails::rows(['Dates' => InboxDetails::dates($r->periods->pluck('date')->unique()->values()->all()), 'Classes' => $r->periods->count(), 'Reason' => $r->reason]),
            'scheduled_at' => InboxDetails::ymd($r->periods->pluck('date')->min()),
            'reference_no' => 'WSP #'.$r->id,
            'requester_name' => $r->teacher?->name ?? '—',
            'filed_at' => $r->submitted_at?->toISOString(),
            'status' => 'Awaiting your approval',
            'summary' => "{$r->reason} · {$dates} · ".$r->periods->count().' class'.($r->periods->count() === 1 ? '' : 'es'),
            'view_url' => route('work-substitution-plans.pdf', $r),
            'sections' => [[
                'title' => 'Work Substitution Plan',
                'fields' => array_merge(
                    [
                        ['label' => 'Teacher', 'value' => $r->teacher?->name ?? '—'],
                        ['label' => 'Reason', 'value' => $r->reason, 'full' => true],
                    ],
                    $r->periods->map(fn ($p) => [
                        'label' => $p->date->format('M j').' · '.substr((string) $p->start_time, 0, 5).'–'.substr((string) $p->end_time, 0, 5),
                        'value' => "{$p->section_label} — {$p->substitute?->name}: {$p->activities}",
                        'full' => true,
                    ])->all(),
                ),
            ]],
        ];
    }

    private function normaliseAssessmentDeletionRequest(ClassRecordAssessmentDeletionRequest $r): array
    {
        $classRecord = $r->quarter?->classRecord;
        $section = $classRecord?->section;
        $sectionLabel = $section ? "G-{$section->levelid} {$section->sectionname}" : '—';

        return [
            'id' => $r->id,
            'type' => 'assessment_deletion_requests',
            'details' => InboxDetails::rows(['Activity date' => InboxDetails::date($r->activity_date), 'Subject' => $classRecord?->subject_name, 'Section' => $sectionLabel]),
            'scheduled_at' => InboxDetails::ymd($r->activity_date),
            'reference_no' => "#{$r->id}",
            'requester_name' => $r->requestedBy?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => "{$r->title} — ".($classRecord?->subject_name ?? '—'),
            'view_url' => $classRecord ? route('class-records.page.show', $classRecord->id) : null,
            'sections' => [
                [
                    'title' => 'Assessment',
                    'fields' => [
                        ['label' => 'Title',       'value' => $r->title],
                        ['label' => 'Category',    'value' => $r->category_name ?? $r->category_code ?? '—'],
                        ['label' => 'Activity Date', 'value' => $r->activity_date?->format('M d, Y') ?? '—'],
                        ['label' => 'Max Score',   'value' => $r->max_score],
                        ['label' => 'Subject',     'value' => $classRecord?->subject_name ?? '—'],
                        ['label' => 'Section',     'value' => $sectionLabel],
                        ['label' => 'Teacher',     'value' => $classRecord?->teacher?->name ?? '—'],
                    ],
                ],
                [
                    'title' => 'Reason for Deletion',
                    'fields' => [
                        ['label' => 'Reason', 'value' => $r->reason, 'full' => true],
                        ['label' => 'Requested By', 'value' => $r->requestedBy?->name ?? '—'],
                        ['label' => 'Filed At', 'value' => $r->created_at?->format('M d, Y h:i A')],
                    ],
                ],
            ],
        ];
    }

    private function normaliseLeaveApplication(LeaveApplication $r): array
    {
        $dates = is_array($r->dates) ? implode(', ', array_map(fn ($d) => Carbon::parse($d)->format('M d, Y'), $r->dates)) : null;

        $edited = $r->edited_at?->format('M d, Y h:i A');

        return [
            'id' => $r->id,
            'type' => 'leave_applications',
            'revision' => (int) $r->revision,
            'details' => InboxDetails::rows(['Leave dates' => (is_array($r->dates) ? InboxDetails::dates($r->dates) : null) ?? InboxDetails::range($r->date_from, $r->date_to), 'Days' => $r->days_applied === null ? null : (float) $r->days_applied, 'Pay' => $r->is_without_pay ? 'Without pay' : null, 'Filing' => $r->filing_label, 'Edited' => $edited]),
            'scheduled_at' => InboxDetails::ymd(is_array($r->dates) && $r->dates ? collect($r->dates)->min() : $r->date_from),
            'reference_no' => $r->control_no ?? "#{$r->id}",
            'requester_name' => $r->user?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => $r->status,
            'summary' => ($r->leaveType?->name ?? 'Leave').' — '.($r->days_applied ?? '?').' day(s)',
            'cancellation_requested' => $r->cancellation_status === 'pending',
            'sections' => [
                [
                    'title' => 'Leave Details',
                    'fields' => [
                        ['label' => 'Control No.',   'value' => $r->control_no ?? '—'],
                        ['label' => 'Leave Type',    'value' => $r->leaveType?->name ?? '—'],
                        ['label' => 'Date From',     'value' => $r->date_from?->format('M d, Y') ?? '—'],
                        ['label' => 'Date To',       'value' => $r->date_to?->format('M d, Y') ?? '—'],
                        ['label' => 'Days Applied',  'value' => $r->days_applied ?? '—'],
                        ['label' => 'Filing',        'value' => $r->filing_label ?? 'On time'],
                        ['label' => 'Specific Dates', 'value' => $dates ?? '—', 'full' => true],
                        ['label' => 'Status',        'value' => $r->status],
                        ['label' => 'Filed At',      'value' => $r->created_at?->format('M d, Y h:i A')],
                        ...($edited ? [['label' => 'Edited', 'value' => $edited]] : []),
                    ],
                ],
                [
                    'title' => 'Reason & Details',
                    'fields' => [
                        ['label' => 'Reason',          'value' => $r->reason ?? '—', 'full' => true],
                        ['label' => 'Leave Details',   'value' => $r->leave_details ?? '—', 'full' => true],
                        ['label' => 'Specify',         'value' => $r->leave_details_specify ?? '—', 'full' => true],
                        ['label' => 'Without Pay',     'value' => $r->is_without_pay ? 'Yes' : 'No'],
                    ],
                ],
                [
                    'title' => 'Approval Trail',
                    'fields' => [
                        ['label' => 'HR Officer',         'value' => $r->hrOfficer?->name ?? '—'],
                        ['label' => 'HR Action',          'value' => $r->hr_officer_action ?? '—'],
                        ['label' => 'HR Remarks',         'value' => $r->hr_officer_remarks ?? '—', 'full' => true],
                        ['label' => 'Academic Unit Head', 'value' => $r->academicUnitHead?->name ?? '—'],
                        ['label' => 'AUH Action',         'value' => $r->auh_action ?? '—'],
                        ['label' => 'AUH Remarks',        'value' => $r->auh_remarks ?? '—', 'full' => true],
                        ['label' => 'Division Chief',     'value' => $r->divisionChief?->name ?? '—'],
                        ['label' => 'DC Action',          'value' => $r->division_chief_action ?? '—'],
                        ['label' => 'DC Remarks',         'value' => $r->division_chief_remarks ?? '—', 'full' => true],
                    ],
                ],
            ],
        ];
    }

    private function normaliseHrDocumentRequest(HrDocumentRequest $r): array
    {
        return [
            'id' => $r->id,
            'type' => 'hr_document_requests',
            'stage_key' => (string) $r->updated_at, // sent back to the OCD after a return: tell them again
            'details' => InboxDetails::rows(['Date needed' => InboxDetails::date($r->needed_at), 'Purpose' => $r->purpose, 'Addressed to' => $r->addressed_to]),
            'scheduled_at' => InboxDetails::ymd($r->needed_at),
            'reference_no' => $r->reference_no,
            'requester_name' => $r->requester?->name ?? '—',
            'filed_at' => $r->submitted_at?->toISOString(),
            'status' => 'Pending OCD Approval',
            'summary' => $r->type?->name ?? 'HR Document',
            'view_url' => route('hr.document-requests.show', $r),
            'sections' => [
                [
                    'title' => 'Document Request',
                    'fields' => [
                        ['label' => 'Document Type', 'value' => $r->type?->name ?? '—'],
                        ['label' => 'Employee Position', 'value' => $r->requester?->position ?? '—'],
                        ['label' => 'Purpose', 'value' => $r->purpose, 'full' => true],
                        ['label' => 'Addressed To', 'value' => $r->addressed_to ?? '—'],
                        ['label' => 'Receiving Agency', 'value' => $r->destination_agency ?? '—'],
                        ['label' => 'Prepared By', 'value' => $r->processor?->name ?? '—'],
                        ['label' => 'Date Needed', 'value' => $r->needed_at?->format('M d, Y') ?? '—'],
                    ],
                ],
                [
                    'title' => 'Prepared Document',
                    'fields' => [
                        ['label' => 'Certification Body', 'value' => $r->document_payload['body'] ?? 'See full document workspace', 'full' => true],
                        ['label' => 'Internal HR Notes', 'value' => $r->internal_notes ?? '—', 'full' => true],
                    ],
                ],
            ],
        ];
    }

    private function normaliseCoaRequest(CoaVisit $r): array
    {
        $dates = $r->date_from?->format('M d, Y')
            .($r->date_to && ! $r->date_to->equalTo($r->date_from) ? ' – '.$r->date_to->format('M d, Y') : '');

        return [
            'id' => $r->id,
            'type' => 'coa_requests',
            'details' => InboxDetails::rows(['Appearance' => InboxDetails::range($r->date_from, $r->date_to), 'Visitors' => $r->certificates->count(), 'Office visited' => $r->office_visited]),
            'scheduled_at' => InboxDetails::ymd($r->date_from),
            'reference_no' => 'COA Request #'.$r->id,
            'requester_name' => $r->requester?->name ?? '—',
            'filed_at' => $r->created_at?->toISOString(),
            'status' => 'Pending OCD Approval',
            'summary' => $r->purpose.' ('.$r->certificates->count().' visitor'.($r->certificates->count() === 1 ? '' : 's').')',
            'sections' => [
                [
                    'title' => 'Visit',
                    'fields' => [
                        ['label' => 'Purpose', 'value' => $r->purpose, 'full' => true],
                        ['label' => 'Date of Appearance', 'value' => $dates],
                        ['label' => 'Office / Unit Visited', 'value' => $r->office_visited ?? '—'],
                        ['label' => 'Requested By', 'value' => trim(($r->requester?->name ?? '—').($r->requester?->position ? ', '.$r->requester->position : ''))],
                        ['label' => 'Remarks', 'value' => $r->remarks ?? '—', 'full' => true],
                    ],
                ],
                [
                    'title' => 'Visitors (each receives a certificate)',
                    'fields' => $r->certificates->map(fn ($c) => [
                        'label' => $c->visitor_name,
                        'value' => trim(($c->position ? $c->position.', ' : '').($c->organization ?? '').' · '.$c->email, ' ·,'),
                        'full' => true,
                    ])->all(),
                ],
            ],
        ];
    }
}
