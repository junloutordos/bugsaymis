<?php

namespace App\Mail;

use App\Models\Student;
use Illuminate\Mail\Mailable;

class StudentSignatureProofCodeMail extends Mailable
{
    public function __construct(public Student $student, public string $code) {}

    public function build(): static
    {
        return $this->subject('Your Atlas signature verification code')
            ->view('emails.student_signature_proof_code')
            ->with(['student' => $this->student, 'code' => $this->code]);
    }
}
