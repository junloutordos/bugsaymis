<?php

namespace App\Mail;

use App\Models\EmployeeFunctionRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class EmployeeFunctionRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public EmployeeFunctionRequest $functionRequest,
        public User $recipient,
        public string $headline,
        public ?string $remarks = null,
    ) {}

    public function build()
    {
        return $this->subject("IPCR function request — {$this->headline}")
            ->view('emails.ipcr-v2.function_request');
    }
}
