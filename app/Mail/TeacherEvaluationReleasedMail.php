<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Str;

class TeacherEvaluationReleasedMail extends Mailable
{
    public function __construct(
        public Period $period,
        public User $teacher,
        public string $pdf,
        public int $version,
        /** @var array{overall:?float, subjects:list<string>} */
        public array $summary = ['overall' => null, 'subjects' => []],
    ) {}

    public function build(): static
    {
        return $this
            ->subject("[CID] Student Evaluation of Teaching Performance — {$this->period->name}")
            ->view('emails.teacher_evaluation_released')
            ->with([
                'teacher' => $this->teacher,
                'period' => $this->period,
                'version' => $this->version,
                'summary' => $this->summary,
                'url' => url("/my-evaluations/{$this->period->id}"),
            ])
            ->attachData($this->pdf, 'Teaching-Performance-Evaluation-'.Str::slug($this->teacher->name).'.pdf', ['mime' => 'application/pdf']);
    }
}
