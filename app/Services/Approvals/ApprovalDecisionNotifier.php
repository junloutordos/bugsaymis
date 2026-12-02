<?php

namespace App\Services\Approvals;

use App\Mail\ApprovalDecisionMail;
use App\Models\User;
use App\Services\Notifications\NotificationPreferenceService;
use App\Support\NotifyMail;
use Illuminate\Support\Facades\DB;

/** "Your request was approved / declined / returned" for modules that send no email of their own. */
class ApprovalDecisionNotifier
{
    /** @param 'approved'|'declined'|'returned' $outcome */
    public static function send(
        ?User $requester, string $label, string $reference, string $outcome,
        array $details = [], ?string $remarks = null, ?string $url = null,
    ): void {
        if (! config('approvals.emails_enabled') || ! $requester?->email) {
            return;
        }

        // After commit: a rolled-back decision sends nothing. A mail problem never fails the decision itself.
        DB::afterCommit(function () use ($requester, $label, $reference, $outcome, $details, $remarks, $url) {
            try {
                $category = NotificationPreferenceService::categoryFor($label);
                NotifyMail::to($requester, $category)->queue(
                    new ApprovalDecisionMail($requester, $label, $reference, $outcome, $details, $remarks, $url)
                );
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}
