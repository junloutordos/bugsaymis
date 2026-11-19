<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;

class SignatureCredentialChangedMail extends Mailable
{
    public function __construct(
        public User $user,
        public string $what,
        public ?string $lockUrl,
        public string $when,
        public ?string $ip = null,
        public ?string $by = null,
    ) {}

    public function build(): static
    {
        return $this->subject('[Security] '.$this->what.' — Atlas digital signature')
            ->view('emails.signature_credential_changed')
            ->with(['user' => $this->user, 'what' => $this->what, 'lockUrl' => $this->lockUrl, 'when' => $this->when, 'ip' => $this->ip, 'by' => $this->by]);
    }
}
