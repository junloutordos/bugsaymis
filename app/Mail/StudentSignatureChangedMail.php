<?php

namespace App\Mail;

use App\Models\Student;
use Illuminate\Mail\Mailable;

class StudentSignatureChangedMail extends Mailable
{
    public function __construct(
        public Student $student,
        public string $what,
        public ?string $lockUrl,
        public string $when,
        public ?string $ip = null,
    ) {}

    public function build(): static
    {
        return $this->subject('[Security] '.$this->what.' — Atlas digital signature')
            ->view('emails.student_signature_changed')
            ->with(['student' => $this->student, 'what' => $this->what, 'lockUrl' => $this->lockUrl, 'when' => $this->when, 'ip' => $this->ip]);
    }
}
