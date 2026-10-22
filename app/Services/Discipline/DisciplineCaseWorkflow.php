<?php

namespace App\Services\Discipline;

use App\Models\Discipline\DisciplineCase;
use App\Models\Discipline\DisciplineCaseRemark;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Status transitions that close, cancel or reopen an Anecdotal Report.
 * Every transition writes a DisciplineCaseRemark so the audit trail survives
 * repeated resolve/reopen cycles (approval snapshots are one-per-step).
 */
class DisciplineCaseWorkflow
{
    public function cancel(DisciplineCase $case, User $user, string $reason): void
    {
        if ($case->isClosed()) {
            throw ValidationException::withMessages([
                'status' => $case->status === 'cancelled'
                    ? 'This case is already cancelled.'
                    : 'A resolved or dismissed case must be reopened before it can be cancelled.',
            ]);
        }

        DB::transaction(function () use ($case, $user, $reason) {
            $from = $case->status;
            $case->update([
                'status'        => 'cancelled',
                'cancelled_by'  => $user->id,
                'cancelled_at'  => now(),
                'cancel_reason' => $reason,
            ]);

            $case->interventions()->where('status', 'active')->update(['status' => 'cancelled']);

            $this->log($case, $user, 'cancel', $reason, $from, 'cancelled', true);
        });
    }

    /** Log the resolve/dismiss outcome (the controller performs the case update). */
    public function logClosure(DisciplineCase $case, User $user, string $outcome, string $notes, string $from): void
    {
        $case->interventions()->where('status', 'active')
            ->update(['status' => $outcome === 'resolved' ? 'completed' : 'cancelled']);

        $this->log($case, $user, $outcome === 'resolved' ? 'resolve' : 'dismiss', $notes, $from, $outcome, true);
    }

    public function reopen(DisciplineCase $case, User $user, string $reason): void
    {
        if (! $case->isClosed()) {
            throw ValidationException::withMessages(['status' => 'Only a closed case can be reopened.']);
        }

        DB::transaction(function () use ($case, $user, $reason) {
            $from = $case->status;
            $case->update([
                'status'        => 'under_review',
                'resolved_by'   => null,
                'resolved_at'   => null,
                'cancelled_by'  => null,
                'cancelled_at'  => null,
                'cancel_reason' => null,
                'reopened_by'   => $user->id,
                'reopened_at'   => now(),
                'reopen_count'  => $case->reopen_count + 1,
            ]);

            $this->log($case, $user, 'reopen', $reason, $from, 'under_review', true);
        });
    }

    public function addRemark(DisciplineCase $case, User $user, string $body, bool $visibleToFiler): DisciplineCaseRemark
    {
        return $this->log($case, $user, 'remark', $body, $case->status, $case->status, $visibleToFiler);
    }

    private function log(DisciplineCase $case, User $user, string $type, string $body, ?string $from, ?string $to, bool $visibleToFiler): DisciplineCaseRemark
    {
        return DisciplineCaseRemark::create([
            'discipline_case_id' => $case->id,
            'user_id'            => $user->id,
            'type'               => $type,
            'body'               => $body,
            'status_from'        => $from,
            'status_to'          => $to,
            'visible_to_filer'   => $visibleToFiler,
        ]);
    }
}
