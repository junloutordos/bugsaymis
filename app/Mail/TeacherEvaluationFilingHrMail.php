<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\Period;
use Illuminate\Mail\Mailable;

class TeacherEvaluationFilingHrMail extends Mailable
{
    public function __construct(public Filing $filing, public Period $period, public string $pdf) {}

    public function build(): static
    {
        return $this
            ->subject("[CID] Records filing {$this->filing->file_code} — {$this->period->name}")
            ->view('emails.teacher_evaluation_filing')
            ->with(['filing' => $this->filing, 'period' => $this->period])
            ->attachData($this->pdf, "{$this->filing->file_code}-v{$this->filing->version}.pdf", ['mime' => 'application/pdf']);
    }
}
