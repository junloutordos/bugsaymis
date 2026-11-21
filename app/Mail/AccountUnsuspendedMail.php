<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AccountUnsuspendedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user) {}

    public function build(): static
    {
        return $this->subject('Your account has been reinstated')
            ->view('emails.account-unsuspended')
            ->with(['recipientName' => $this->user->name]);
    }
}
