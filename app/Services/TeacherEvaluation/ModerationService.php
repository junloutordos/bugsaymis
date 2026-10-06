<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class ModerationService
{
    private const FIELDS = ['strengths', 'suggestions'];

    /** @return array{strengths: array, suggestions: array} CID view: everything, hidden flagged. */
    public function comments(Result $result): array
    {
        $rows = $this->group($result)->get(['id', 'strengths', 'suggestions', 'strengths_hidden', 'suggestions_hidden'])
            ->shuffle($result->id); // seeded: stable per result, unrelated to submission order

        $out = ['strengths' => [], 'suggestions' => []];
        foreach ($rows as $r) {
            foreach (self::FIELDS as $field) {
                if ($r->{$field} !== null && $r->{$field} !== '') {
                    $out[$field][] = ['response_id' => (int) $r->id, 'text' => $r->{$field}, 'hidden' => (bool) $r->{$field.'_hidden'}];
                }
            }
        }

        return $out;
    }

    /** @return array{strengths: string[], suggestions: string[]} */
    public function visibleComments(Result $result): array
    {
        $all = $this->comments($result);

        return [
            'strengths' => collect($all['strengths'])->where('hidden', false)->pluck('text')->values()->all(),
            'suggestions' => collect($all['suggestions'])->where('hidden', false)->pluck('text')->values()->all(),
        ];
    }

    /** @return array{strengths: string[], suggestions: string[]} What a teacher/AUH/PDF may show. */
    public function teacherComments(Result $result): array
    {
        return $result->comments_visible_to_teacher
            ? $this->visibleComments($result)
            : ['strengths' => [], 'suggestions' => []];
    }

    public function setHidden(Result $result, int $responseId, string $field, bool $hidden, User $by): void
    {
        if (! in_array($field, self::FIELDS, true)) {
            throw new \InvalidArgumentException('Unknown comment field.');
        }
        $response = $this->group($result)->findOrFail($responseId);
        $response->update([$field.'_hidden' => $hidden, 'moderated_by' => $by->id]);
    }

    private function group(Result $result): Builder
    {
        return Response::query()
            ->where('period_id', $result->period_id)->where('teacher_id', $result->teacher_id)
            ->where('subject_id', $result->subject_id)->where('grade_level', $result->grade_level);
    }
}
