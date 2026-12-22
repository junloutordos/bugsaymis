<?php

namespace App\Services\HR;

use App\Enums\ApprovalStep;
use App\Models\HR\LeaveApplication;
use App\Models\User;
use App\Services\HR\DTRService;
use App\Services\NotificationService;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use App\Services\SnapshotService;
use Illuminate\Support\Facades\DB;

/**
 * ApprovalService (Leave)
 *
 * Handles the leave approval workflow and writes immutable
 * ApprovalSnapshot records via SnapshotService.
 *
 * Stage 1 — hr_officer        : certified   | rejected  (pending       → hr_verified)
 * Stage 2 — academic_unit_head: recommended | rejected  (hr_verified   → auh_verified)
 *   (CID teaching faculty only — skipped for everyone else)
 * Stage 3 — division_chief    : forwarded   | rejected  (hr_verified/auh_verified → forwarded)
 * Stage 4 — campus_director   : approved    | rejected  (forwarded     → approved)
 */
class ApprovalService
{
    /** How the stages read in messages to the employee. */
    private const STAGE_LABELS = [
        'hr_officer'         => 'HR Officer',
        'academic_unit_head' => 'Academic Unit Head',
        'division_chief'     => 'Division Chief',
        'campus_director'    => 'Campus Director',
    ];

    public function __construct(
        private LeaveCreditService    $credits,
        private SnapshotService       $snapshots,
        private DTRService            $dtr,
        private IPCRWorkflowService   $ipcrWorkflow,
    ) {}

    /**
     * Process a leave approval action for any of the workflow stages.
     *
     * Writes the approval snapshot inside the same DB transaction so the
     * snapshot is always in sync with the FK columns on leave_applications.
     *
     * @param  LeaveApplication  $application
     * @param  string            $stage    hr_officer | academic_unit_head | division_chief | campus_director
     * @param  string            $action   certified | recommended | forwarded | approved | rejected
     * @param  string            $remarks
     * @param  User              $approver
     */
    /**
     * Whether this person's post lets them act at a stage. hr.leave.approve is also held by Division Chiefs and
     * Academic Unit Heads, so alone it does not make someone the HR Officer or the Campus Director. The unit head
     * and division chief stages are limited to the applicant's own head and chief by the controller.
     */
    public function mayActAtStage(\App\Models\User $authority, string $stage): bool
    {
        if ($authority->isSuperAdmin()) {
            return true;
        }

        return match ($stage) {
            // Two spellings of "manage employees" are in use; the HR role holds both, chiefs and unit heads neither.
            'hr_officer'      => $authority->hasPermission('hr.leave.approve')
                && $authority->hasAnyPermission(['hr.employee.manage', 'hr.employees.manage']),
            'campus_director' => $authority->hasRole('OCD'),
            default           => true,
        };
    }

    public function processLeave(
        LeaveApplication $application,
        string           $stage,
        string           $action,
        string           $remarks,
        User             $approver,
        int              $seenRevision = 0,
    ): void {
        DB::transaction(function () use ($application, $stage, $action, $remarks, $approver, $seenRevision) {
            // Lock the row so an edit and a decision cannot overlap, and decide on what is stored now.
            $application = LeaveApplication::lockForUpdate()->findOrFail($application->id);
            if ((int) $application->revision !== $seenRevision) {
                throw \Illuminate\Validation\ValidationException::withMessages(['revision' => LeaveApplication::STALE_MESSAGE]);
            }

            $requiresAuh = $application->user
                ? $this->ipcrWorkflow->requiresLeaveAuhRecommendation($application->user)
                : false;

            // Enforce the serial workflow — a stage can only be processed while
            // the application is sitting at the status that stage is meant to act on.
            // Without this, the "Review Stage" selector lets any authorized approver
            // skip stages (e.g. jump straight to Campus Director on a still-pending app).
            $expectedStatus = [
                'hr_officer'         => 'pending',
                'academic_unit_head' => 'hr_verified',
                'division_chief'     => $requiresAuh ? 'auh_verified' : 'hr_verified',
                'campus_director'    => 'forwarded',
            ][$stage] ?? null;

            abort_unless(
                $expectedStatus !== null && $application->status === $expectedStatus,
                409,
                "This application is not currently awaiting the {$stage} stage (current status: {$application->status})."
            );

            if ($stage === 'academic_unit_head') {
                abort_unless($requiresAuh, 409, 'This application does not require Academic Unit Head recommendation.');
            }

            switch ($stage) {

                case 'hr_officer':
                    abort_unless(in_array($action, ['certified', 'rejected']), 422);

                    $newStatus = 'rejected';
                    if ($action === 'certified') {
                        // Division Chiefs have no DC above them — skip straight to
                        // the Campus Director / OCD stage. Same for staff of a division
                        // whose chief is the Campus Director herself (ERR-2026-0200):
                        // there is nobody to recommend above HR, and the OCD stage is hers.
                        $newStatus = ($application->user?->hasRole('DivisionChief')
                            || $this->divisionChiefIsCampusDirector($application->user))
                            ? 'forwarded'
                            : 'hr_verified';
                    }

                    $application->update([
                        'hr_officer_id'      => $approver->id,
                        'hr_officer_action'  => $action,
                        'hr_officer_at'      => now(),
                        'hr_officer_remarks' => $remarks,
                        'status'             => $newStatus,
                    ]);
                    $this->snapshots->recordApproval(
                        approvable: $application,
                        step:       ApprovalStep::LEAVE_HR_OFFICER,
                        sequence:   1,
                        action:     $action,
                        approver:   $approver,
                        remarks:    $remarks,
                    );

                    // Head of Agency (OCD): nobody sits above her, so HR's
                    // certification of the leave credits is the last step.
                    if ($action === 'certified' && $this->isHeadOfAgency($application->user)) {
                        $this->completeHeadOfAgencyApproval($application, $approver);
                    }
                    break;

                case 'academic_unit_head':
                    abort_unless(in_array($action, ['recommended', 'rejected']), 422);
                    $application->update([
                        'auh_id'      => $approver->id,
                        'auh_action'  => $action,
                        'auh_at'      => now(),
                        'auh_remarks' => $remarks,
                        'status'      => $action === 'recommended' ? 'auh_verified' : 'rejected',
                    ]);
                    $this->snapshots->recordApproval(
                        approvable: $application,
                        step:       ApprovalStep::LEAVE_ACADEMIC_UNIT_HEAD,
                        sequence:   2,
                        action:     $action,
                        approver:   $approver,
                        remarks:    $remarks,
                    );
                    if ($action === 'rejected') {
                        $this->credits->restoreLeaveCredits($application->id, $approver->id);
                    }
                    break;

                case 'division_chief':
                    abort_unless(in_array($action, ['forwarded', 'rejected']), 422);
                    $application->update([
                        'division_chief_id'      => $approver->id,
                        'division_chief_action'  => $action,
                        'division_chief_at'      => now(),
                        'division_chief_remarks' => $remarks,
                        'status'                 => $action,
                    ]);
                    $this->snapshots->recordApproval(
                        approvable: $application,
                        step:       ApprovalStep::LEAVE_DIVISION_CHIEF,
                        sequence:   3,
                        action:     $action,
                        approver:   $approver,
                        remarks:    $remarks,
                    );
                    if ($action === 'rejected') {
                        $this->credits->restoreLeaveCredits($application->id, $approver->id);
                    }
                    break;

                case 'campus_director':
                    abort_unless(in_array($action, ['approved', 'rejected']), 422);
                    $application->update([
                        'approved_by'      => $approver->id,
                        'approval_action'  => $action,
                        'approved_at'      => now(),
                        'approval_remarks' => $remarks,
                        'status'           => $action,
                    ]);
                    $this->snapshots->recordApproval(
                        approvable: $application,
                        step:       ApprovalStep::LEAVE_CAMPUS_DIRECTOR,
                        sequence:   4,
                        action:     $action,
                        approver:   $approver,
                        remarks:    $remarks,
                    );
                    if ($action === 'approved') {
                        $this->credits->applyLeaveDeduction($application->id, $approver->id);
                        $this->dtr->applyLeaveToExistingDtrRecords($application);
                    } else {
                        $this->credits->restoreLeaveCredits($application->id, $approver->id);
                    }
                    // Push notification to applicant on final approval (a decline is notified for every stage below)
                    if ($application->user && $action === 'approved') {
                        NotificationService::notifyUser(
                            $application->user,
                            'Leave Application',
                            "Leave #{$application->id}",
                            'Approved by Campus Director',
                            route('hr.leave.index'),
                            $remarks,
                        );
                    }
                    break;
            }

            // Only a final answer is emailed: a rejection at any stage, or the Campus Director's approval.
            if ($action === 'rejected') {
                // A decline at any stage reaches the employee in the bell with the reason, pointing at the leave itself.
                if ($application->user) {
                    NotificationService::notifyUser(
                        $application->user,
                        'Leave Application',
                        $application->control_no ?? "Leave #{$application->id}",
                        'Declined by '.(self::STAGE_LABELS[$stage] ?? 'the approver'),
                        route('hr.leave.show', $application->id),
                        $remarks,
                    );
                }
                $this->emailDecision($application, 'declined', $remarks);
            } elseif ($stage === 'campus_director') {
                $this->emailDecision($application, 'approved', $remarks);
            }
        });
    }

    private function emailDecision(LeaveApplication $application, string $outcome, ?string $remarks): void
    {
        \App\Services\Approvals\ApprovalDecisionNotifier::send(
            $application->user,
            'Leave Application',
            $application->control_no ?? "#{$application->id}",
            $outcome,
            array_filter([
                'Leave type' => $application->leaveType?->name,
                'Dates' => \App\Support\Approvals\InboxDetails::dates($application->dates ?? [])
                    ?? \App\Support\Approvals\InboxDetails::range($application->date_from, $application->date_to),
                'Days' => (float) $application->days_applied,
                'Filing' => $application->filing_label,
            ]),
            $remarks ?: null,
            route('hr.leave.show', $application->id),
        );
    }

    /** Whether the applicant's division is headed by the Campus Director (role OCD). */
    private function divisionChiefIsCampusDirector(?User $applicant): bool
    {
        if (! $applicant?->division_id) {
            return false;
        }

        $chiefId = \App\Models\Division::where('id', $applicant->division_id)->value('division_chief_id');

        return $chiefId && $this->isHeadOfAgency(User::find($chiefId));
    }

    public const HEAD_OF_AGENCY_REMARKS = 'Automatically approved: applicant is the Head of Agency (approved on HR certification).';

    /** The OCD is the Head of Agency; her leave has no approver above HR certification. */
    public function isHeadOfAgency(?User $user): bool
    {
        return (bool) $user?->hasRole('OCD');
    }

    /**
     * Final (Campus Director) approval of a Head of Agency's leave, applied once HR has
     * certified it. Runs the same side effects as a normal final approval: credit
     * deduction, DTR sync and the applicant notification. The applicant is recorded
     * as the approver; that combination (approved_by === user_id) marks the
     * application as auto-approved, since a user can never approve their own leave.
     *
     * @param  User  $recorder  Whoever triggered it (the HR officer, or the applicant when run from the backfill command).
     */
    public function completeHeadOfAgencyApproval(LeaveApplication $application, User $recorder): void
    {
        DB::transaction(function () use ($application, $recorder) {
            if ($application->status === 'approved') {
                return;
            }

            $applicant = $application->user;

            $application->update([
                'approved_by'      => $applicant->id,
                'approval_action'  => 'approved',
                'approved_at'      => now(),
                'approval_remarks' => self::HEAD_OF_AGENCY_REMARKS,
                'status'           => 'approved',
            ]);

            $this->snapshots->recordApproval(
                approvable: $application,
                step:       ApprovalStep::LEAVE_CAMPUS_DIRECTOR,
                sequence:   4,
                action:     'approved',
                approver:   $applicant,
                remarks:    self::HEAD_OF_AGENCY_REMARKS,
            );

            // applyLeaveDeduction() requires the row to already be 'approved'.
            $this->credits->applyLeaveDeduction($application->id, $recorder->id);
            $this->dtr->applyLeaveToExistingDtrRecords($application);

            NotificationService::notifyUser(
                $applicant,
                'Leave Application',
                "Leave #{$application->id}",
                'Approved (automatic, after HR certification)',
                route('hr.leave.index'),
            );
            $this->emailDecision($application, 'approved', self::HEAD_OF_AGENCY_REMARKS);
        });
    }

    /**
     * Record the Campus Director signature for an auto-approved leave on the Head of
     * Agency's behalf. She cannot enter a PIN at HR certification time, so this rests
     * on the PIN-verified submission signature she gave when filing; the signature is
     * flagged `auto_approved` in its metadata. Idempotent.
     */
    public function signHeadOfAgencyApproval(LeaveApplication $application): bool
    {
        try {
            $alreadySigned = \App\Models\DigitalSignature::where('signable_type', LeaveApplication::class)
                ->where('signable_id', $application->id)
                ->get()
                ->contains(fn ($sig) => ($sig->metadata['stage'] ?? null) === 'campus_director');

            if ($alreadySigned) {
                return true;
            }

            app(\App\Services\DigitalSignatureService::class)->sign(
                signer:        $application->user,
                signableType:  LeaveApplication::class,
                signableId:    $application->id,
                documentTitle: "Leave Application #{$application->id}",
                contentToHash: LeaveApplication::class . $application->id . 'campus_director',
                metadata:      ['stage' => 'campus_director', 'auto_approved' => true],
            );

            return true;
        } catch (\Throwable $e) {
            logger()->error('Head of Agency auto-approval signature failed', [
                'leave_application_id' => $application->id,
                'error'                => $e->getMessage(),
            ]);

            return false;
        }
    }
}
