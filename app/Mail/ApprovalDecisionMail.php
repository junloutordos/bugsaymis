<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ApprovalDecisionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $requester,
        public string $label,
        public string $reference,
        public string $outcome,
        public array $details = [],
        public ?string $remarks = null,
        public ?string $url = null,
    ) {}

    public function build()
    {
        return $this->subject("{$this->label} {$this->reference} — ".ucfirst($this->outcome))
            ->view('emails.approvals.decision');
    }
}
