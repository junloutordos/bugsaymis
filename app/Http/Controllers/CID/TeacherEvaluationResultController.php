<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ModerationService;
use App\Services\TeacherEvaluation\ReleaseService;
use App\Services\TeacherEvaluation\RemarksService;
use App\Services\TeacherEvaluation\ResultService;
use App\Services\TeacherEvaluation\ScoringService;
use App\Services\TeacherEvaluation\UnitResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherEvaluationResultController extends Controller
{
    public function __construct(
        private ScoringService $scoring,
        private UnitResolver $units,
        private ReleaseService $release,
        private ResultService $results,
        private ModerationService $moderation,
        private RemarksService $remarks,
    ) {}

    public function index(Request $request, Period $period): JsonResponse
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
                'needs_remarks' => $this->release->needsRemarks($r),
                'released' => $r->isReleased(),
                'released_at' => $r->released_at?->toIso8601String(),
                'release_version' => (int) $r->release_version,
            ])->all();

        $signing = app(\App\Services\TeacherEvaluation\ReleaseSigningService::class);

        return response()->json([
            'results' => $results,
            'signing' => $signing->readiness($request->user()),
            'can_release' => $signing->canSign($request->user()),
        ]);
    }

    public function show(Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);

        return response()->json([
            'sheet' => $this->results->sheet($result),
            'comments' => $this->moderation->comments($result),
            'remarks' => [
                'positive' => $result->remarks_positive,
                'suggestions' => $result->remarks_suggestions,
                'status' => $result->remarks_status,
            ],
            'small' => $result->respondent_count < (int) config('teacher_evaluation.min_respondents_for_comments'),
            'released' => ['at' => $result->released_at?->toIso8601String(), 'version' => (int) $result->release_version],
        ]);
    }

    public function moderate(Request $request, Period $period, Result $result, string $handle): JsonResponse
    {
        $this->scoped($period, $result);
        $data = $request->validate(['field' => 'required|in:strengths,suggestions', 'hidden' => 'required|boolean']);
        $this->moderation->setHidden($result, $handle, $data['field'], (bool) $data['hidden'], $request->user());
        AuditLogger::log([
            'action' => 'teacher_eval.comment.'.($data['hidden'] ? 'hide' : 'unhide'), 'auditable_type' => Result::class,
            'auditable_id' => $result->id, 'new_values' => ['field' => $data['field']],
        ]);

        return response()->json(['ok' => true]);
    }

    public function draftRemarks(Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);
        try {
            $this->remarks->draft($result);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['positive' => $result->remarks_positive, 'suggestions' => $result->remarks_suggestions, 'status' => $result->remarks_status]);
    }

    public function saveRemarks(Request $request, Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);
        $data = $request->validate(['remarks_positive' => 'nullable|string|max:4000', 'remarks_suggestions' => 'nullable|string|max:4000']);
        $this->remarks->save($result, $data['remarks_positive'] ?? null, $data['remarks_suggestions'] ?? null);

        return response()->json(['status' => $result->fresh()->remarks_status]);
    }

    public function approveRemarks(Period $period, Result $result): JsonResponse
    {
        $this->scoped($period, $result);
        try {
            $this->remarks->approve($result);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => 'teacher_eval.remarks.approve', 'auditable_type' => Result::class, 'auditable_id' => $result->id]);

        return response()->json(['status' => 'approved']);
    }

    private function scoped(Period $period, Result $result): void
    {
        abort_unless($result->period_id === $period->id, 404);
    }
}
