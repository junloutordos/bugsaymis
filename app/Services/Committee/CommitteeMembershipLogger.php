<?php

namespace App\Services\Committee;

use App\Models\CommitteeMembershipLog;

/** Append-only roster history (joined / left / role changed / term dates changed) shown on the committee timeline. */
class CommitteeMembershipLogger
{
    public function record(int $committeeId, int $userId, string $action, ?string $role = null, ?string $fromRole = null, ?string $note = null): void
    {
        CommitteeMembershipLog::create([
            'committee_id' => $committeeId,
            'user_id'      => $userId,
            'action'       => $action,
            'role'         => $role,
            'from_role'    => $fromRole,
            'performed_by' => auth()->id(),
            'note'         => $note,
        ]);
    }
}
