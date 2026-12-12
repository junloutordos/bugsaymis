<?php

namespace App\Mail;

use App\Models\Student;
use Illuminate\Mail\Mailable;

/** Asks a student who has not yet answered the ALP adviser evaluation to do so before it closes. */
class SeaapReminderMail extends Mailable
{
    public function __construct(public Student $student, public string $periodName, public ?string $closesOn) {}

    public function build(): static
    {
        return $this->subject('Please answer your ALP adviser evaluation')
            ->view('emails.seaap_reminder')
            ->with(['student' => $this->student, 'periodName' => $this->periodName, 'closesOn' => $this->closesOn, 'url' => url('/student-portal/alp-evaluation')]);
    }
}
