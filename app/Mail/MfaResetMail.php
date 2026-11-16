<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MfaResetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $employee, public ?string $resetBy = null) {}

    public function build()
    {
        return $this->subject('Your Atlas two-step sign-in was reset')
            ->view('emails.mfa_reset')
            ->with(['employee' => $this->employee, 'resetBy' => $this->resetBy]);
    }
}
