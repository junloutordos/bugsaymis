<?php

namespace App\Mail\ClassRecord;

use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ClassRecordQuarterDecisionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ClassRecordQuarterApproval $approval,
        public User $recipient,
        public string $outcome,          // approved | returned | unlock_approved | unlock_declined
        public ?User $by = null,
    ) {}

    public function build(): static
    {
        $r = $this->approval->classRecord;
        $q = $this->approval->quarter;
        $reason = e((string) $this->approval->reason);
        $name = e($r->subject_name);
        $section = e($r->year_level_section);
        [$subject, $headline, $intro] = match ($this->outcome) {
            'approved' => ["Class Record Approved — Q{$q}", "Quarter {$q} Approved and Locked", "Your class record for <strong>{$name}</strong> ({$section}) — Quarter {$q} has been approved and is now locked."],
            'returned' => ["Class Record Returned — Q{$q}", "Quarter {$q} Returned", "Your submission for <strong>{$name}</strong> ({$section}) — Quarter {$q} was returned: {$reason}"],
            'unlock_approved' => ["Unlock Approved — Q{$q}", "Quarter {$q} Unlocked", "Your unlock request for <strong>{$name}</strong> ({$section}) — Quarter {$q} was approved. You can edit it now and must resubmit it for approval."],
            default => ["Unlock Declined — Q{$q}", "Unlock Request Declined", "Your unlock request for <strong>{$name}</strong> ({$section}) — Quarter {$q} was declined: {$reason}"],
        };

        return $this->subject($subject)->view('emails.class-record-quarter-decision')->with([
            'recipientName' => $this->recipient->name,
            'headline' => $headline,
            'intro' => $intro,
            'extraRows' => [
                'Subject' => $r->subject_name,
                'Section' => $r->year_level_section,
                'Quarter' => "Q{$q}",
                'School Year' => $r->school_year,
            ],
            'viewUrl' => route('class-records.page.show', $r),
            'btnLabel' => 'View Class Record',
            'headerColor' => '#6366f1',
        ]);
    }
}
