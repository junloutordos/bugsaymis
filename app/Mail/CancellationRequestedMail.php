<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * "Someone asked to cancel a leave / gate pass" — sent to HR, to Administrators when no chief can decide,
 * and to a Division Chief for leave. Links to the Approvals Inbox (login required); the change itself is
 * never made from the email.
 */
class CancellationRequestedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $label,
        public string $controlNo,
        public User $requester,
        public array $details,
        public ?string $reason,
        public string $audience,
        public string $inboxUrl,
    ) {}

    public function build()
    {
        return $this->subject("{$this->label} Cancellation Requested — {$this->controlNo}")
            ->view('emails.cancellation_requested');
    }
}
