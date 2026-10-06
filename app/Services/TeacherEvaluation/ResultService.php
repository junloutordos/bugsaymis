<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ResultService
{
    public function __construct(private ScoringService $scoring) {}

    public function compute(Period $period): int
    {
        $sections = $this->scoring->sectionsFor($period->form);
        $min = (int) config('teacher_evaluation.min_respondents_for_comments');
        $groups = Response::where('period_id', $period->id)
            ->groupBy('teacher_id', 'subject_id', 'grade_level')
            ->get(['teacher_id', 'subject_id', 'grade_level']);

        $count = 0;
        foreach ($groups as $g) {
            $key = [
                'period_id' => $period->id, 'teacher_id' => $g->teacher_id,
                'subject_id' => $g->subject_id, 'grade_level' => $g->grade_level,
            ];
            if (Result::where($key)->whereNotNull('released_at')->exists()) {
                continue; // released results are frozen
            }

            $respondents = $this->responses($key)->count('r.id');
            $itemMeans = $this->responses($key)
                ->join('teacher_eval_response_items as ri', 'ri.response_id', '=', 'r.id')
                ->groupBy('ri.item_id')->selectRaw('ri.item_id, AVG(ri.score) as mean')
                ->pluck('mean', 'item_id')->map(fn ($m) => (float) $m)->all();
            $sectionMeans = $this->scoring->sectionMeans($itemMeans, $sections);

            $breakdown = $this->responses($key)
                ->join('teacher_eval_response_items as ri', 'ri.response_id', '=', 'r.id')
                ->leftJoin('sections as sec', 'sec.id', '=', 'r.section_id')
                ->groupBy('r.section_id', 'sec.sectionname')
                ->selectRaw('r.section_id, sec.sectionname as section, COUNT(DISTINCT r.id) as respondents, AVG(ri.score) as mean')
                ->orderBy('sec.sectionname')->get()
                ->map(fn ($r) => [
                    'section_id' => $r->section_id ? (int) $r->section_id : null, 'section' => $r->section,
                    'respondents' => (int) $r->respondents, 'mean' => (float) $r->mean,
                ])->all();

            $enrolled = Task::where('period_id', $period->id)->where('teacher_id', $g->teacher_id)
                ->where('subject_id', $g->subject_id)->where('grade_level', $g->grade_level)
                ->where('status', '!=', 'excused')->count();

            Result::updateOrCreate($key, [
                'respondent_count' => $respondents,
                'enrolled_count' => $enrolled,
                'item_scores' => $itemMeans,
                'section_scores' => $sectionMeans,
                'section_breakdown' => $breakdown,
                'gwa' => $this->scoring->gwa($sectionMeans, $sections),
                'comments_visible_to_teacher' => $respondents >= $min,
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Respondent-weighted overall mean and per-section means across a teacher's results.
     *
     * @param  iterable<Result>  $results
     * @return array{overall: ?float, sections: array<int, ?float>}
     */
    public function rollup(iterable $results): array
    {
        $parts = [];
        $sectionParts = [];
        foreach ($results as $r) {
            if ($r->gwa === null) {
                continue;
            }
            $parts[] = ['mean' => (float) $r->gwa, 'weight' => (int) $r->respondent_count];
            foreach (($r->section_scores ?? []) as $sectionId => $mean) {
                if ($mean !== null) {
                    $sectionParts[$sectionId][] = ['mean' => (float) $mean, 'weight' => (int) $r->respondent_count];
                }
            }
        }

        return [
            'overall' => $this->scoring->weightedOverall($parts),
            'sections' => array_map(fn ($p) => $this->scoring->weightedOverall($p), $sectionParts),
        ];
    }

    /** One CID-17 result sheet: item/section means rounded to 2 decimals. */
    public function sheet(Result $result): array
    {
        $result->loadMissing(['teacher:id,name', 'subject:id,name']);
        $form = $result->period()->first()->form()->with('sections.items')->first();
        $items = $result->item_scores ?? [];
        $sections = $result->section_scores ?? [];

        return [
            'result_id' => $result->id,
            'teacher' => $result->teacher?->name,
            'subject' => $result->subject?->name,
            'grade_level' => (int) $result->grade_level,
            'respondents' => (int) $result->respondent_count,
            'enrolled' => (int) $result->enrolled_count,
            'gwa' => $this->scoring->round($result->gwa),
            'sections' => $form->sections->map(fn ($s) => [
                'id' => $s->id, 'number' => $s->number, 'title' => $s->title, 'weight' => (int) $s->weight,
                'mean' => $this->scoring->round($sections[$s->id] ?? null),
                'items' => $s->items->map(fn ($i) => [
                    'id' => $i->id, 'number' => $i->number, 'text' => $i->text,
                    'mean' => $this->scoring->round($items[$i->id] ?? null),
                ])->values()->all(),
            ])->values()->all(),
            'breakdown' => collect($result->section_breakdown ?? [])->map(fn ($b) => [
                'section_id' => $b['section_id'], 'section' => $b['section'],
                'respondents' => $b['respondents'], 'mean' => $this->scoring->round($b['mean']),
            ])->all(),
        ];
    }

    private function responses(array $key): Builder
    {
        return DB::table('teacher_eval_responses as r')
            ->where('r.period_id', $key['period_id'])->where('r.teacher_id', $key['teacher_id'])
            ->where('r.subject_id', $key['subject_id'])->where('r.grade_level', $key['grade_level']);
    }
}
