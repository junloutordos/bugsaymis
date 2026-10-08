<?php

namespace App\Services\ClassRecord;

use App\Mail\ClassRecord\ClassRecordQuarterDecisionMail;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;

class QuarterApprovalNotifier
{
    private function ref(Approval $a): string
    {
        $r = $a->classRecord;

        return "{$r->subject_name} — {$r->year_level_section} — Q{$a->quarter}";
    }

    private function url(Approval $a): string
    {
        return route('class-records.page.show', $a->class_record_id);
    }

    private function teachers(Approval $a)
    {
        return User::whereIn('id', $a->classRecord->allTeacherIds())->get();
    }

    /** The people who must act next (empty for terminal statuses). */
    public function nextApprovers(Approval $a)
    {
        return match ($a->status) {
            Approval::STATUS_AWAITING_AUH => User::whereKey($a->auh_user_id)->get(),
            Approval::STATUS_AWAITING_ACIDAA => User::whereKey($a->acidaa_user_id)->get(),
            Approval::STATUS_AWAITING_CID => User::whereHas('roles', fn ($q) => $q->where('name', 'CID Chief'))
                ->where('status', '<>', 'inactive')->get(),
            default => collect(),
        };
    }

    public function handoff(Approval $a): void
    {
        $label = $a->type === Approval::TYPE_UNLOCK ? 'Unlock request — awaiting your approval' : 'Awaiting your check';
        foreach ($this->nextApprovers($a) as $user) {
            NotificationService::notifyUser($user, 'Class Record', $this->ref($a), $label, $this->url($a));
        }
    }

    public function returned(Approval $a, User $by): void
    {
        foreach ($this->teachers($a) as $t) {
            NotificationService::notifyUser($t, 'Class Record', $this->ref($a), 'Returned by '.$by->name, $this->url($a), $a->reason);
            Mail::to($t)->queue(new ClassRecordQuarterDecisionMail($a, $t, 'returned', $by));
        }
    }

    public function approved(Approval $a): void
    {
        foreach ($this->teachers($a) as $t) {
            NotificationService::notifyUser($t, 'Class Record', $this->ref($a), 'Approved and locked', $this->url($a));
            Mail::to($t)->queue(new ClassRecordQuarterDecisionMail($a, $t, 'approved', $a->cidBy));
        }
    }

    public function unlockDecided(Approval $a): void
    {
        $approved = $a->status === Approval::STATUS_APPROVED;
        foreach ($this->teachers($a) as $t) {
            NotificationService::notifyUser($t, 'Class Record', $this->ref($a), $approved ? 'Unlock approved' : 'Unlock declined', $this->url($a), $a->reason);
            Mail::to($t)->queue(new ClassRecordQuarterDecisionMail($a, $t, $approved ? 'unlock_approved' : 'unlock_declined', $a->cidBy));
        }
    }
}
