<?php

namespace App\Mail;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AccountSuspendedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $reason,
        public ?Carbon $until = null,
    ) {}

    public function build(): static
    {
        return $this->subject('Your account has been suspended')
            ->view('emails.account-suspended')
            ->with([
                'recipientName' => $this->user->name,
                'reason' => $this->reason,
                'until' => $this->until,
            ]);
    }
}
