<?php

namespace App\Mail;

use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\User;
use Illuminate\Mail\Mailable;

class TeacherEvaluationPlanApprovedMail extends Mailable
{
    public function __construct(public ImprovementPlan $plan, public User $recipient) {}

    public function build(): static
    {
        $this->plan->loadMissing(['period', 'teacher', 'actions']);

        return $this
            ->subject("[CID] Improvement plan approved — {$this->plan->teacher->name}")
            ->view('emails.teacher_evaluation_plan_approved')
            ->with(['plan' => $this->plan, 'recipient' => $this->recipient]);
    }
}
