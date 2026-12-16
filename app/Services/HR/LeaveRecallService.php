<?php

namespace App\Services\HR;

use App\Models\Division;
use App\Models\HR\LeaveApplication;
use App\Models\HR\LeaveRecall;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recall of an employee from approved leave for exigency of service. The Division Chief recommends, the Campus
 * Director decides; HR cannot start one. Approval hands the dates, credits, DTR days and substitutions to the same
 * code that employee cancellations use (partial when only some dates are recalled, whole otherwise).
 */
class LeaveRecallService
{
    public const MIN_EXIGENCY = 20;
    public const MIN_REMARKS  = 10;

    /** Locked DTR days left showing the leave after the last approve() (HR unlocks them). */
    public int $lockedDtr = 0;

    public function __construct(
        private LeavePartialCancellationService $partial,
        private LeaveCancellationService $whole,
        private ApprovalService $approvals,
    ) {}

    /**
     * May $chief recommend a recall of this leave: own division's approved leave of a recallable type with a date still to come.
     *
     * @param  array<int, int>|null  $chiefDivisionIds  the chief's division ids when the caller already has them (lists), to skip the lookup
     */
    public function canRecommend(User $chief, LeaveApplication $leave, ?array $chiefDivisionIds = null): bool
    {
        $leave->loadMissing(['user', 'leaveType']);

        if (! $leave->leaveType?->recallable || $leave->status !== 'approved' || ! $leave->user) {
            return false;
        }
        if ($leave->user_id === $chief->id || $this->approvals->isHeadOfAgency($leave->user)) {
            return false;
        }
        $divisionId = $leave->user->division_id;
        $isChiefOfIt = $chiefDivisionIds !== null
            ? in_array($divisionId, $chiefDivisionIds, true)
            : ($divisionId && Division::where('id', $divisionId)->where('division_chief_id', $chief->id)->exists());
        if (! $isChiefOfIt) {
            return false;
        }

        return $this->upcomingDates($leave) !== [];
    }

    /** @return array<int, string> the leave's dates that are today or later */
    public function upcomingDates(LeaveApplication $leave): array
    {
        $today = now()->toDateString();

        return array_values(array_filter($leave->leaveDates(), fn ($d) => $d >= $today));
    }

    /**
     * @param  array<int, string>  $dates
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function recommend(LeaveApplication $leave, User $chief, array $dates, string $exigency): LeaveRecall
    {
        if (! $this->canRecommend($chief, $leave)) {
            throw new AuthorizationException('You cannot recommend a recall of this leave.');
        }

        $exigency = trim($exigency);
        if (mb_strlen($exigency) < self::MIN_EXIGENCY) {
            throw ValidationException::withMessages(['exigency' => ['State the exigency of service in at least '.self::MIN_EXIGENCY.' characters.']]);
        }

        $selected = collect($dates)->map(fn ($d) => \Carbon\Carbon::parse($d)->toDateString())->unique()->sort()->values()->all();
        if ($selected === []) {
            throw ValidationException::withMessages(['dates' => ['Choose the dates to recall.']]);
        }
        if (array_diff($selected, $this->upcomingDates($leave)) !== []) {
            throw ValidationException::withMessages(['dates' => ['Only today and later dates of this leave can be recalled.']]);
        }

        return DB::transaction(function () use ($leave, $chief, $selected, $exigency) {
            LeaveApplication::whereKey($leave->id)->lockForUpdate()->first();

            // Throws for dates outside the leave and for leave that cannot be trimmed (legacy, service credits).
            $this->partial->normaliseSelection($leave, $selected);

            $open = LeaveRecall::where('leave_application_id', $leave->id)->where('status', LeaveRecall::STATUS_RECOMMENDED)->lockForUpdate()->get();
            if ($open->contains(fn (LeaveRecall $r) => array_intersect((array) $r->dates, $selected) !== [])) {
                throw ValidationException::withMessages(['dates' => ['Some of these dates are already in an open recall.']]);
            }

            return LeaveRecall::create([
                'recall_no'            => $this->nextNumber(),
                'leave_application_id' => $leave->id,
                'dates'                => $selected,
                'days'                 => LeavePartialCancellationService::daysFor($selected),
                'exigency'             => $exigency,
                'status'               => LeaveRecall::STATUS_RECOMMENDED,
                'recommended_by'       => $chief->id,
                'recommended_at'       => now(),
            ]);
        });
    }

    public function withdraw(LeaveRecall $recall, User $chief): void
    {
        if ($recall->recommended_by !== $chief->id) {
            throw new AuthorizationException('Only the chief who recommended this recall can withdraw it.');
        }

        DB::transaction(function () use ($recall) {
            $locked = LeaveRecall::whereKey($recall->id)->lockForUpdate()->firstOrFail();
            $this->requireOpen($locked);
            $locked->update(['status' => LeaveRecall::STATUS_WITHDRAWN]);
        });
    }

    public function reject(LeaveRecall $recall, User $decider, string $remarks): void
    {
        $this->authoriseDecision($recall, $decider);
        $this->requireRemarks($remarks);

        DB::transaction(function () use ($recall, $decider, $remarks) {
            $locked = LeaveRecall::whereKey($recall->id)->lockForUpdate()->firstOrFail();
            $this->requireOpen($locked);
            $locked->update([
                'status' => LeaveRecall::STATUS_REJECTED, 'decided_by' => $decider->id,
                'decided_at' => now(), 'decision_remarks' => trim($remarks),
            ]);
        });
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function approve(LeaveRecall $recall, User $decider, ?string $remarks): LeaveRecall
    {
        $this->authoriseDecision($recall, $decider);
        $this->lockedDtr = 0;

        DB::transaction(function () use ($recall, $decider, $remarks) {
            $locked = LeaveRecall::whereKey($recall->id)->lockForUpdate()->firstOrFail();
            $this->requireOpen($locked);

            $leave = LeaveApplication::with(['user', 'leaveType'])->lockForUpdate()->findOrFail($locked->leave_application_id);
            if ($leave->status !== 'approved') {
                throw ValidationException::withMessages(['dates' => ['This leave is no longer approved, so there is nothing to recall.']]);
            }

            // Days already taken are never given back, and a type switched off since the recommendation no longer qualifies.
            if (! $leave->leaveType?->recallable) {
                throw ValidationException::withMessages(['recall' => ['This leave type can no longer be recalled.']]);
            }
            if (array_diff((array) $locked->dates, $this->upcomingDates($leave)) !== []) {
                throw ValidationException::withMessages(['dates' => ['Some of the recalled dates have already passed. Withdraw this recall and recommend the dates still ahead.']]);
            }

            // null = every date that carries a leave day: the whole application goes. Throws if the dates are no longer on the leave.
            $dates = $this->partial->normaliseSelection($leave, (array) $locked->dates);

            // The recall's reason is the one that goes on the record, so an open employee request is dropped.
            if ($leave->cancellation_status === 'pending') {
                $leave->update([
                    'cancellation_requested_by' => null, 'cancellation_requested_at' => null, 'cancellation_reason' => null,
                    'cancellation_status' => null, 'cancellation_dates' => null,
                ]);
            }

            $reason = 'Recalled for exigency of service ('.$locked->recall_no.'): '.$locked->exigency;
            if ($dates === null) {
                $restored = (float) $leave->days_deducted;
                $this->lockedDtr = $this->whole->cancelWhole($leave, $decider, $reason, $remarks);
            } else {
                $result = $this->partial->apply($leave, $dates, $decider, $reason, $remarks);
                $restored = (float) $result['restored'];
                $this->lockedDtr = (int) $result['locked_dtr'];
            }

            $locked->update([
                'status' => LeaveRecall::STATUS_APPROVED, 'decided_by' => $decider->id, 'decided_at' => now(),
                'decision_remarks' => $remarks !== null ? trim($remarks) : null, 'credits_restored' => $restored,
            ]);
        });

        return $recall->fresh();
    }

    public function acknowledge(LeaveRecall $recall, User $employee): void
    {
        $recall->loadMissing('leaveApplication');
        if ($recall->leaveApplication?->user_id !== $employee->id) {
            throw new AuthorizationException('Only the recalled employee can acknowledge this.');
        }
        if ($recall->status !== LeaveRecall::STATUS_APPROVED) {
            throw ValidationException::withMessages(['recall' => ['This recall has not been approved.']]);
        }
        if ($recall->acknowledged_at === null) {
            $recall->update(['acknowledged_at' => now()]);
        }
    }

    /** The Campus Director (or a super admin), never on their own leave. */
    public function canDecide(User $user, LeaveRecall $recall): bool
    {
        $recall->loadMissing('leaveApplication');
        if ($recall->leaveApplication?->user_id === $user->id) {
            return false;
        }

        return OcdCancellationScope::isOcd($user) || $user->isSuperAdmin();
    }

    private function authoriseDecision(LeaveRecall $recall, User $user): void
    {
        if (! $this->canDecide($user, $recall)) {
            throw new AuthorizationException('Only the Campus Director can decide a recall.');
        }
    }

    private function requireOpen(LeaveRecall $recall): void
    {
        if ($recall->status !== LeaveRecall::STATUS_RECOMMENDED) {
            throw ValidationException::withMessages(['recall' => ['This recall has already been '.$recall->status.'.']]);
        }
    }

    private function requireRemarks(string $remarks): void
    {
        if (mb_strlen(trim($remarks)) < self::MIN_REMARKS) {
            throw ValidationException::withMessages(['remarks' => ['Give your reason in at least '.self::MIN_REMARKS.' characters.']]);
        }
    }

    /** RC-{year}-{4-digit sequence}; called inside the recommend() transaction. */
    private function nextNumber(): string
    {
        $prefix = 'RC-'.now()->year.'-';
        $last = LeaveRecall::where('recall_no', 'like', $prefix.'%')->lockForUpdate()->orderByDesc('recall_no')->value('recall_no');
        $seq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
