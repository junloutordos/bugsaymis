<?php

namespace App\Services\IHeat;

use App\Models\IHeat\Assessment;
use App\Models\IHeat\Event;
use App\Models\Division;
use App\Models\IHeat\Signoff;
use App\Models\User;

/** Shapes an assessment for the pages. The employee never sees which committee member did what. */
class AssessmentPresenter
{
    private const EMPLOYEE_LABELS = [
        'started'         => 'You started your assessment',
        'restarted'       => 'You started a new assessment',
        'submitted'       => 'You submitted your assessment',
        'resubmitted'     => 'You submitted your assessment again',
        'edited'          => 'You updated your answers',
        'review_started'  => 'Committee review started',
        'member_approved' => 'A committee member approved it',
        'adjusted'        => 'The committee adjusted a score',
        'returned'        => 'The committee sent it back to you',
        'declined'        => 'The committee declined your assessment',
        'approved'        => 'Approved by the committee',
    ];

    public const COMPONENT_TITLES = ['a' => 'A · Nature of work', 'b' => 'B · Workplace hazard level', 'c' => 'C · Severity of potential harm', 'd' => 'D · Residual risk', 'e' => 'E · Other hazard conditions'];

    public function forEmployee(Assessment $a): array
    {
        $a->loadMissing('cycle', 'events', 'signoffs');
        $approved = $a->status === Assessment::APPROVED;
        $done     = $a->signoffs->where('decision', Signoff::APPROVED)->count();
        $adjusted = collect((array) $a->adjustments)->map(function ($adj, $component) use ($a) {
            $event = $a->events->where('type', 'adjusted')->filter(fn ($e) => ($e->meta['component'] ?? null) === $component)->last();

            // Reviewer names are never shown to the employee: only what changed and why.
            return ['reason' => $adj['reason'], 'from' => $event?->meta['score_from'] ?? $a->declared_scores[$component] ?? null, 'to' => ($a->final_scores ?? [])[$component] ?? null];
        })->all();
        // The employee sees the committee's numbers once approved, and provisionally as soon as a score has been adjusted.
        $showFinal = $approved || $adjusted !== [];

        return [
            'id'              => $a->id,
            'reference'       => $a->reference(),
            'status'          => $a->status,
            'revision'        => $a->revision,
            'editable'        => $a->isEditableByOwner() && $a->cycle->isOpen(),
            // Submitted but not yet opened by the committee: the owner may still correct it.
            'revisable'       => $a->status === Assessment::SUBMITTED && $a->cycle->isOpen(),
            'workstation'     => $a->workstation,
            'answers'         => $a->answers ?? new \stdClass,
            'feedback'        => $a->feedback,
            'has_evidence'    => $a->evidence_key !== null,
            'declared_scores' => $a->declared_scores,
            'declared_index'  => $a->declared_index,
            'declared_category' => (float) $a->declared_index > 3 ? 'High Risk' : 'Low Risk',
            'final_scores'    => $showFinal ? $a->final_scores : null,
            'final_index'     => $showFinal ? $a->final_index : null,
            'category'        => $showFinal ? $a->category : null,
            'provisional'     => ! $approved && $adjusted !== [],
            'adjusted'        => $adjusted,
            'submitted_at'    => $a->submitted_at?->toIso8601String(),
            'decided_at'      => $a->decided_at?->toIso8601String(),
            'tracker'         => $this->tracker($a),
            'progress'        => $a->status === Assessment::UNDER_REVIEW ? ['approved' => $done, 'of' => $a->signoffs->count()] : null,
            'events'          => $a->events->map(fn (Event $e) => $this->employeeEvent($e, $a))->values()->all(),
        ];
    }


    private const REVIEWER_LABELS = [
        'started'         => 'Employee started the assessment',
        'restarted'       => 'Employee started a new assessment',
        'submitted'       => 'Employee submitted',
        'resubmitted'     => 'Employee resubmitted',
        'edited'          => 'Employee corrected the answers',
        'review_started'  => 'Review started',
        'member_approved' => 'Approved',
        'adjusted'        => 'Adjusted a score',
        'returned'        => 'Returned to the employee',
        'declined'        => 'Declined',
        'approved'        => 'Final approval (all reviewers)',
    ];

    /** The full picture for a committee member: who did what, every signoff, and what this reviewer may do. */
    public function forReviewer(Assessment $a, User $viewer): array
    {
        $a->loadMissing('cycle', 'user', 'events.actor', 'signoffs.user');
        $mine = $a->signoffs->firstWhere('user_id', $viewer->id);
        $open = $a->status === Assessment::UNDER_REVIEW;
        $employee = $a->user;

        return [
            'id'              => $a->id,
            'reference'       => $a->reference(),
            'status'          => $a->status,
            'revision'        => $a->revision,
            'cycle'           => $a->cycle->name,
            'employee'        => [
                'name' => $employee->name, 'position' => $employee->position, 'category' => $employee->emp_category,
                'office' => $employee->officeName(), 'division' => $employee->division_id ? Division::whereKey($employee->division_id)->value('division_name') : null,
            ],
            'workstation'     => $a->workstation,
            'answers'         => $a->answers ?? new \stdClass,
            'feedback'        => $a->feedback,
            'has_evidence'    => $a->evidence_key !== null,
            'declared_scores' => $a->declared_scores,
            'declared_index'  => $a->declared_index,
            'final_scores'    => $a->final_scores,
            'final_index'     => $a->final_index,
            'category'        => $a->category,
            'adjustments'     => collect((array) $a->adjustments)->map(fn ($adj) => [
                'value' => $adj['value'], 'reason' => $adj['reason'], 'at' => $adj['at'],
                'by' => User::whereKey($adj['by'])->value('name'),
            ])->all() ?: new \stdClass,
            'signoffs'        => $a->signoffs->map(fn (Signoff $s) => [
                'name' => $s->user?->name, 'decision' => $s->decision, 'remarks' => $s->remarks,
                'decided_at' => $s->decided_at?->toIso8601String(), 'mine' => $s->user_id === $viewer->id,
            ])->values()->all(),
            'my_signoff'      => $mine ? ['decision' => $mine->decision] : null,
            'can_begin'       => $a->status === Assessment::SUBMITTED,
            'can_decide'      => $open && $mine?->decision === Signoff::PENDING,
            'can_adjust'      => $open && $mine !== null,
            'rubric'          => $a->rubric_snapshot,
            'tracker'         => $this->tracker($a),
            'submitted_at'    => $a->submitted_at?->toIso8601String(),
            'decided_at'      => $a->decided_at?->toIso8601String(),
            'events'          => $a->events->map(fn (Event $e) => [
                'id' => $e->id, 'type' => $e->type, 'label' => self::REVIEWER_LABELS[$e->type] ?? 'Update',
                'actor' => $e->actor?->name, 'body' => $e->body, 'meta' => $e->meta, 'at' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return array{steps: list<string>, current: int, complete: bool} */
    public function tracker(Assessment $a): array
    {
        $final = match ($a->status) {
            Assessment::RETURNED => 'Returned to you',
            Assessment::APPROVED => 'Approved',
            Assessment::DECLINED => 'Declined',
            default              => 'Final decision',
        };

        return [
            'steps'    => ['Draft', 'Submitted', 'Under review', $final],
            'current'  => match ($a->status) {
                Assessment::DRAFT        => 0,
                Assessment::SUBMITTED    => 1,
                Assessment::UNDER_REVIEW => 2,
                default                  => 3,
            },
            'complete' => in_array($a->status, [Assessment::APPROVED, Assessment::DECLINED], true),
        ];
    }

    private function employeeEvent(Event $e, Assessment $a): array
    {
        $meta = (array) $e->meta;

        return [
            'id'       => $e->id,
            'type'     => $e->type,
            'label'    => self::EMPLOYEE_LABELS[$e->type] ?? 'Update',
            'body'     => in_array($e->type, ['returned', 'declined', 'adjusted'], true) ? $e->body : null,
            'comments' => $e->type === 'returned' ? ($meta['comments'] ?? null) : null,
            'change'   => $e->type === 'adjusted' ? ['component' => $meta['component'] ?? null, 'from' => $meta['score_from'] ?? $meta['from'] ?? null, 'to' => $meta['score_to'] ?? $meta['to'] ?? null] : null,
            'mine'     => $e->actor_id === $a->user_id,
            'at'       => $e->created_at?->toIso8601String(),
        ];
    }
}
