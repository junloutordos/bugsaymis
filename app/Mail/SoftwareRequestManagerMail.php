<?php

namespace App\Mail;

use App\Models\SoftwareRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SoftwareRequestManagerMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public SoftwareRequest $softwareRequest, public User $manager, public string $label, public ?string $note = null) {}

    public function build(): static
    {
        return $this
            ->subject("[{$this->softwareRequest->request_no}] {$this->label}: {$this->softwareRequest->title}")
            ->view('emails.software_request_manager');
    }
}
