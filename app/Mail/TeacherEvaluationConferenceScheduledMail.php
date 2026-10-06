<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\Conference;
use App\Models\User;
use Illuminate\Mail\Mailable;

class TeacherEvaluationConferenceScheduledMail extends Mailable
{
    public function __construct(public Conference $conference, public User $recipient) {}

    public function build(): static
    {
        $this->conference->loadMissing(['period', 'teacher']);

        return $this
            ->subject("[CID] Evaluation conference scheduled — {$this->conference->period->name}")
            ->view('emails.teacher_evaluation_conference')
            ->with([
                'conference' => $this->conference,
                'recipient' => $this->recipient,
                'teacher' => $this->conference->teacher,
                'when' => $this->conference->scheduled_at->format('F j, Y g:i A'),
            ]);
    }
}
