<?php

namespace App\Mail;

use App\Models\SoftwareRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SoftwareRequestDecisionMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public SoftwareRequest $softwareRequest, public string $label, public ?string $note = null) {}

    public function build(): static
    {
        return $this
            ->subject("[{$this->softwareRequest->request_no}] {$this->label}: {$this->softwareRequest->title}")
            ->view('emails.software_request_decision');
    }
}
