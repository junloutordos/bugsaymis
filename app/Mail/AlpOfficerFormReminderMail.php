<?php

namespace App\Mail;

use App\Models\Student;
use Illuminate\Mail\Mailable;

/** Reminds the ALP President/Treasurer that QMS forms are waiting for their e-signature. */
class AlpOfficerFormReminderMail extends Mailable
{
    /** @param array<int, array{title: string, form_code: ?string, slot: string, stale: bool}> $forms */
    public function __construct(public Student $student, public array $forms, public string $program) {}

    public function build(): static
    {
        return $this->subject('ALP forms waiting for your signature')
            ->view('emails.alp_officer_form_reminder')
            ->with(['student' => $this->student, 'forms' => $this->forms, 'program' => $this->program, 'url' => url('/student-portal/alp')]);
    }
}
