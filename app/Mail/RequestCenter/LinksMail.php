<?php

namespace App\Mail\RequestCenter;

use Illuminate\Mail\Mailable;

class LinksMail extends Mailable
{
    public function __construct(public array $links) {}

    public function build(): self
    {
        return $this->subject('Your request tracking links')->view('emails.request-center.links');
    }
}
