<?php

namespace App\Services\Atlas\Dyna;

use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;

/**
 * Finds the student a person means, however it was typed: "Juan Dela Cruz", "Dela Cruz, Juan", a nickname, a system ID,
 * an LRN, accents or a small typo. Never guesses between two students: it returns who matches (name and grade only, no
 * other personal details) so the asker can choose.
 */
class StudentFinder
{
    use MatchesNames;

    /** @return array{status:'found',student:Student}|array{status:'ambiguous',candidates:list<array<string,mixed>>}|array{status:'none'} */
    public function find(string $typed): array
    {
        $typed = trim($typed);
        $tokens = $this->tokens($typed);
        if ($typed === '' || $tokens === []) {
            return ['status' => 'none'];
        }

        // A system ID or LRN is exact: it settles who is meant.
        $exact = Student::where('pisaysystemID', $typed)->orWhere('pisaysystemID2', $typed)->orWhere('lrn', $typed)->first();
        if ($exact) {
            return ['status' => 'found', 'student' => $exact];
        }

        $scored = Student::query()->get(['id', 'firstname', 'middlename', 'lastname', 'nickname'])
            ->map(fn (Student $s) => ['student' => $s, 'score' => $this->scoreName($tokens, trim("{$s->lastname} {$s->firstname} {$s->middlename}"), (string) ($s->nickname ?? ''))])
            ->filter(fn ($r) => $r['score'] >= 40)
            ->sortByDesc('score')->values();

        if ($scored->isEmpty()) {
            return ['status' => 'none'];
        }

        $best = $scored->first()['score'];
        $top = $scored->where('score', $best);
        if ($top->count() === 1 && ($best >= 60 || $scored->count() === 1)) {
            return ['status' => 'found', 'student' => Student::find($top->first()['student']->id)];
        }

        $candidates = $scored->take(6);
        $grades = StudentEnrollment::whereIn('student_id', $candidates->pluck('student.id'))->orderBy('id')->pluck('grade_level', 'student_id');

        return ['status' => 'ambiguous', 'candidates' => $candidates->map(fn ($r) => [
            'name' => $r['student']->full_name,
            'grade_level' => $grades[$r['student']->id] ?? null,
        ])->all()];
    }
}
