<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;

class SignatureProofCodeMail extends Mailable
{
    public function __construct(public User $user, public string $code) {}

    public function build(): static
    {
        return $this->subject('Your Atlas signature verification code')
            ->view('emails.signature_proof_code')
            ->with(['user' => $this->user, 'code' => $this->code]);
    }
}
