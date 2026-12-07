<?php

namespace App\Services\HR;

use App\Models\HR\LeaveApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a whole leave application: credits restored if they had been deducted (only true once the
 * leave reached 'approved'), any active substitution revoked, the DTR days released, and the
 * application marked cancelled. Dropping only some dates is LeavePartialCancellationService.
 */
class LeaveCancellationService
{
    public function __construct(
        private LeaveCreditService $credits,
        private SubstitutionService $substitutions,
        private DTRService $dtr,
    ) {}

    /** @return int locked DTR days that still show this leave (HR must unlock them) */
    public function cancelWhole(LeaveApplication $leave, User $actor, ?string $reason, ?string $decidedRemarks = null): int
    {
        $wasApproved = $leave->status === 'approved';

        DB::transaction(function () use ($leave, $actor, $reason, $decidedRemarks, $wasApproved) {
            if ($wasApproved) {
                $this->credits->restoreLeaveCredits($leave->id, $actor->id);
            }

            $this->substitutions->revokeForCancelledAbsence($leave);

            $leave->update([
                'status'                        => 'cancelled',
                'cancellation_requested_by'     => $leave->cancellation_requested_by ?? $actor->id,
                'cancellation_requested_at'     => $leave->cancellation_requested_at ?? now(),
                'cancellation_reason'           => $leave->cancellation_reason ?? $reason,
                'cancellation_status'           => 'approved',
                'cancellation_decided_by'       => $actor->id,
                'cancellation_decided_at'       => now(),
                'cancellation_decision_remarks' => $decidedRemarks,
            ]);
        });

        // Days that had been marked on leave in the DTR go back to being ordinary days.
        return $wasApproved ? $this->dtr->releaseLeaveDates($leave, $leave->leaveDates()) : 0;
    }
}
