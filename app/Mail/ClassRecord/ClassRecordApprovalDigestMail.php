<?php

namespace App\Mail\ClassRecord;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ClassRecordApprovalDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  array<int, array{label: string, waiting_days: int, url: string}>  $items */
    public function __construct(
        public User $recipient,
        public array $items,
        public bool $overdue = false,
    ) {}

    public function build(): static
    {
        $n = count($this->items);
        $rows = [];
        foreach ($this->items as $i) {
            $rows[$i['label']] = "waiting {$i['waiting_days']} day".($i['waiting_days'] === 1 ? '' : 's');
        }

        return $this->subject(($this->overdue ? 'Overdue: ' : '')."{$n} class record approval".($n === 1 ? '' : 's').' waiting for you')
            ->view('emails.class-record-quarter-decision')
            ->with([
                'recipientName' => $this->recipient->name,
                'headline' => $this->overdue ? 'Class record approvals are overdue' : 'Class record approvals are waiting',
                'intro' => $this->overdue
                    ? "{$n} class record approval".($n === 1 ? ' has' : 's have').' been waiting at your step for five days or more. Teachers cannot continue until it is signed or returned.'
                    : "{$n} class record approval".($n === 1 ? ' is' : 's are').' waiting for your check. Open the Approvals inbox to review and sign.',
                'extraRows' => $rows,
                'viewUrl' => route('approvals.inbox'),
                'btnLabel' => 'Open Approvals Inbox',
                'headerColor' => $this->overdue ? '#dc2626' : '#6366f1',
            ]);
    }
}
