<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** Content-free notice to a parent/guardian: an ALP anecdotal report waits for their signature behind a secure link. */
class AlpAnecdotalParentMail extends Mailable
{
    public function __construct(public string $url, public string $program, public string $expires) {}

    public function build(): static
    {
        return $this->subject('An ALP report is waiting for your signature')->view('emails.alp_anecdotal_parent');
    }
}
