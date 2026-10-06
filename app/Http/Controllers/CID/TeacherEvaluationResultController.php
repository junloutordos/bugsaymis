<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\TeacherEvaluation\ScoringService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Http\JsonResponse;

class TeacherEvaluationResultController extends Controller
{
    public function __construct(private ScoringService $scoring, private UnitResolver $units) {}

    public function index(Period $period): JsonResponse
    {
        $low = (float) config('teacher_evaluation.low_rating_threshold');
        $min = (int) config('teacher_evaluation.min_respondents_for_comments');

        $results = Result::with(['teacher:id,name', 'subject:id,name'])->where('period_id', $period->id)->get()
            ->sortBy(fn ($r) => ($r->teacher?->name ?? '').'|'.($r->subject?->name ?? ''))->values()
            ->map(fn ($r) => [
                'id' => $r->id,
                'teacher_id' => (int) $r->teacher_id,
                'teacher' => $r->teacher?->name,
                'subject' => $r->subject?->name,
                'unit' => $r->teacher ? $this->units->unitFor($r->teacher)?->name : null,
                'grade_level' => (int) $r->grade_level,
                'respondents' => (int) $r->respondent_count,
                'enrolled' => (int) $r->enrolled_count,
                'gwa' => $this->scoring->round($r->gwa),
                'low' => $r->gwa !== null && $r->gwa < $low,
                'small' => $r->respondent_count < $min,
                'remarks_status' => $r->remarks_status,
                'released' => $r->isReleased(),
                'released_at' => $r->released_at?->toIso8601String(),
                'release_version' => (int) $r->release_version,
            ])->all();

        return response()->json(['results' => $results]);
    }
}
