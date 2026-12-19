<?php

namespace App\Services\IHeat;

use App\Models\IHeat\Assessment;
use App\Models\IHeat\Event;
use App\Models\IHeat\Signoff;

/** Shapes an assessment for the pages. The employee never sees which committee member did what. */
class AssessmentPresenter
{
    private const EMPLOYEE_LABELS = [
        'started'         => 'You started your assessment',
        'restarted'       => 'You started a new assessment',
        'submitted'       => 'You submitted your assessment',
        'resubmitted'     => 'You submitted your assessment again',
        'review_started'  => 'Committee review started',
        'member_approved' => 'A committee member approved it',
        'adjusted'        => 'The committee adjusted a score',
        'returned'        => 'The committee sent it back to you',
        'declined'        => 'The committee declined your assessment',
        'approved'        => 'Approved by the committee',
    ];

    public function forEmployee(Assessment $a): array
    {
        $a->loadMissing('cycle', 'events', 'signoffs');
        $approved = $a->status === Assessment::APPROVED;
        $done     = $a->signoffs->where('decision', Signoff::APPROVED)->count();

        return [
            'id'              => $a->id,
            'reference'       => $a->reference(),
            'status'          => $a->status,
            'revision'        => $a->revision,
            'editable'        => $a->isEditableByOwner() && $a->cycle->isOpen(),
            'workstation'     => $a->workstation,
            'answers'         => $a->answers ?? new \stdClass,
            'feedback'        => $a->feedback,
            'has_evidence'    => $a->evidence_key !== null,
            'declared_scores' => $a->declared_scores,
            'declared_index'  => $a->declared_index,
            // The committee's final numbers are the employee's only once approved.
            'final_scores'    => $approved ? $a->final_scores : null,
            'final_index'     => $approved ? $a->final_index : null,
            'category'        => $approved ? $a->category : null,
            'submitted_at'    => $a->submitted_at?->toIso8601String(),
            'decided_at'      => $a->decided_at?->toIso8601String(),
            'tracker'         => $this->tracker($a),
            'progress'        => $a->status === Assessment::UNDER_REVIEW ? ['approved' => $done, 'of' => $a->signoffs->count()] : null,
            'events'          => $a->events->map(fn (Event $e) => $this->employeeEvent($e, $a))->values()->all(),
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
            'change'   => $e->type === 'adjusted' ? ['component' => $meta['component'] ?? null, 'from' => $meta['from'] ?? null, 'to' => $meta['to'] ?? null] : null,
            'mine'     => $e->actor_id === $a->user_id,
            'at'       => $e->created_at?->toIso8601String(),
        ];
    }
}
