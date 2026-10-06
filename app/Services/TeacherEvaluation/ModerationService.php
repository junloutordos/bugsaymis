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
                    $out[$field][] = ['handle' => $this->handle($result, (int) $r->id, $field), 'text' => $r->{$field}, 'hidden' => (bool) $r->{$field.'_hidden'}];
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

    /**
     * Opaque per-field handle for one comment. The response primary key is auto-increment (it follows
     * submission order), so it never leaves the server; strengths and suggestions of the same response
     * get unrelated handles so they cannot be linked to one author.
     */
    public function handle(Result $result, int $responseId, string $field): string
    {
        return substr(hash_hmac('sha256', "{$result->id}|{$responseId}|{$field}", (string) config('app.key')), 0, 24);
    }

    public function setHidden(Result $result, string $handle, string $field, bool $hidden, User $by): void
    {
        if (! in_array($field, self::FIELDS, true)) {
            throw new \InvalidArgumentException('Unknown comment field.');
        }
        $id = $this->group($result)->get(['id'])
            ->first(fn ($r) => hash_equals($this->handle($result, (int) $r->id, $field), $handle))?->id;
        if (! $id) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(Response::class);
        }
        Response::whereKey($id)->update([$field.'_hidden' => $hidden, 'moderated_by' => $by->id]);
    }

    private function group(Result $result): Builder
    {
        return Response::query()
            ->where('period_id', $result->period_id)->where('teacher_id', $result->teacher_id)
            ->where('subject_id', $result->subject_id)->where('grade_level', $result->grade_level);
    }
}
