<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Support\Carbon;

class BoardService
{
    public function __construct(
        private ResultService $results,
        private UnitResolver $units,
        private ScoringService $scoring,
        private ReminderService $reminders,
    ) {}

    public function build(Period $period): array
    {
        $groups = Result::where('period_id', $period->id)->get()->groupBy('teacher_id');
        $teachers = User::whereIn('id', $groups->keys())->get()->keyBy('id');
        $conferences = Conference::where('period_id', $period->id)->get()->keyBy('teacher_id');
        $plans = ImprovementPlan::where('period_id', $period->id)->with('actions')->get()->keyBy('teacher_id');
        $today = Carbon::today();

        $rows = $groups->map(function ($group, $teacherId) use ($teachers, $conferences, $plans, $today) {
            $teacher = $teachers[$teacherId] ?? null;
            if (! $teacher) {
                return null; // a deleted account must not break the board
            }
            $c = $conferences[$teacherId] ?? null;
            $p = $plans[$teacherId] ?? null;

            return [
                'teacher_id' => (int) $teacherId,
                'teacher' => $teacher->name,
                'unit' => $this->units->unitFor($teacher)?->name,
                'gwa' => $this->scoring->round($this->results->rollup($group)['overall']),
                'released' => $group->every(fn ($r) => $r->isReleased()),
                'conference' => $c ? [
                    'id' => $c->id, 'status' => $c->status, 'venue' => $c->venue,
                    'scheduled_at' => $c->scheduled_at?->toIso8601String(), 'held_at' => $c->held_at?->toIso8601String(),
                    'acknowledged' => $c->teacher_ack_at !== null,
                ] : null,
                'plan' => $p ? [
                    'id' => $p->id, 'status' => $p->status,
                    'actions_total' => $p->actions->count(),
                    'actions_done' => $p->actions->whereIn('status', ['done', 'dropped'])->count(),
                    'actions_overdue' => $p->actions->filter(fn ($a) => in_array($a->status, ['pending', 'in_progress'], true)
                        && $a->due_date && $a->due_date->lt($today))->count(),
                ] : null,
            ];
        })->filter()->sortBy(fn ($r) => $r['gwa'] ?? 99)->values()->all();

        $last = $this->reminders->lastRun();

        return [
            'rows' => $rows,
            'reminders' => ['last_ran_at' => $last?->ran_at?->toIso8601String(), 'stale' => $this->reminders->isStale()],
        ];
    }
}
