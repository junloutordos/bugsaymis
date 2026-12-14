<?php

namespace App\Mail\RequestCenter;

use Illuminate\Mail\Mailable;

class CodeMail extends Mailable
{
    public function __construct(public string $code) {}

    public function build(): self
    {
        return $this->subject('Your verification code')->view('emails.request-center.code');
    }
}
