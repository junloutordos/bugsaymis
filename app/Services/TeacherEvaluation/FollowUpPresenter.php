<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;

/** One shape of conference + plan for every audience; confidential fields only when the viewer is allowed. */
class FollowUpPresenter
{
    public function __construct(private ConferenceService $conferences, private PlanService $plans) {}

    public function detail(Period $period, User $teacher, User $viewer, bool $withSuggestions = false): array
    {
        $keys = ['period_id' => $period->id, 'teacher_id' => $teacher->id];
        $c = Conference::where($keys)->first();
        $p = ImprovementPlan::where($keys)->with('actions')->first();

        return [
            'conference' => $c ? $this->conference($c, $viewer) : null,
            'plan' => $p ? $this->plan($p) : null,
            'suggestions' => $withSuggestions && $p ? $this->plans->suggestedFocus($p) : [],
        ];
    }

    private function conference(Conference $c, User $viewer): array
    {
        $allowed = $this->conferences->canViewNotes($c, $viewer);

        return [
            'id' => $c->id, 'status' => $c->status, 'venue' => $c->venue,
            'scheduled_at' => $c->scheduled_at?->toIso8601String(), 'held_at' => $c->held_at?->toIso8601String(),
            'acknowledged' => $c->teacher_ack_at !== null,
            'notes' => ($allowed && $c->status === 'held') ? $this->conferences->notesFor($c, $viewer) : null,
            'teacher_comment' => $allowed ? $c->teacher_comment : null,
        ];
    }

    private function plan(ImprovementPlan $p): array
    {
        return [
            'id' => $p->id, 'auh_id' => $p->auh_id ? (int) $p->auh_id : null, 'status' => $p->status, 'return_note' => $p->return_note,
            'teacher_agreed_at' => $p->teacher_agreed_at?->toIso8601String(),
            'auh_confirmed_at' => $p->auh_confirmed_at?->toIso8601String(),
            'chief_approved_at' => $p->chief_approved_at?->toIso8601String(),
            'completed_at' => $p->completed_at?->toIso8601String(),
            'actions' => $p->actions->map(fn ($a) => [
                'id' => $a->id, 'section_id' => $a->section_id, 'focus' => $a->focus, 'action' => $a->action, 'timeline' => $a->timeline,
                'due_date' => $a->due_date?->toDateString(), 'status' => $a->status, 'progress_note' => $a->progress_note,
            ])->values()->all(),
        ];
    }
}
