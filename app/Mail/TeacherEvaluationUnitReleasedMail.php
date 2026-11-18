<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Str;

class TeacherEvaluationUnitReleasedMail extends Mailable
{
    /** @param array{unit_names:list<string>, teachers:int, results:int, mean:?float, below_threshold:int} $stats */
    public function __construct(
        public Period $period,
        public User $head,
        public string $pdf,
        public int $version,
        public array $stats,
        public ?string $url = null,
    ) {}

    public function build(): static
    {
        $subject = "[CID] Unit Evaluation Results — {$this->period->name}";
        if ($this->version > 1) {
            $subject .= " (Updated – version {$this->version})";
        }

        return $this
            ->subject($subject)
            ->view('emails.teacher_evaluation_unit_released')
            ->with([
                'head' => $this->head,
                'period' => $this->period,
                'version' => $this->version,
                'stats' => $this->stats,
                'url' => $this->url ?? url("/unit-evaluations/{$this->period->id}"),
            ])
            ->attachData($this->pdf, 'Unit-Evaluation-Summary-'.Str::slug($this->period->name).'.pdf', ['mime' => 'application/pdf']);
    }
}
