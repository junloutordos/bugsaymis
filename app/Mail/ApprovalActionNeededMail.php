<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** One item waiting for one approver. Links to the Approvals Inbox (sign-in required); nothing is decided from email. */
class ApprovalActionNeededMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, mixed> only what the email shows */
    public array $item;

    public function __construct(public User $approver, public string $tabType, public string $tabLabel, array $item)
    {
        $this->item = collect($item)->only(['reference_no', 'requester_name', 'summary', 'status', 'details', 'delegated_for'])->all();
    }

    public function envelopeSubject(): string
    {
        return "For your approval: {$this->tabLabel} {$this->item['reference_no']} — {$this->item['requester_name']}";
    }

    public function build()
    {
        return $this->subject($this->envelopeSubject())
            ->view('emails.approvals.action-needed', ['inboxUrl' => route('approvals.inbox', ['tab' => $this->tabType])]);
    }
}
