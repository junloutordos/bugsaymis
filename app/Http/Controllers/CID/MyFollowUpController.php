<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\ConferenceService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Every action is scoped to the signed-in teacher; no teacher id is ever taken from the request. */
class MyFollowUpController extends Controller
{
    public function __construct(private ConferenceService $conferences, private PlanService $plans) {}

    public function acknowledge(Request $request, Period $period): JsonResponse
    {
        $comment = $request->validate(['comment' => 'nullable|string|max:2000'])['comment'] ?? null;
        $conference = Conference::where('period_id', $period->id)->where('teacher_id', $request->user()->id)->firstOrFail();

        return $this->run('conference.acknowledge', $period, fn () => $this->conferences->acknowledge($conference, $request->user(), $comment));
    }

    public function agree(Request $request, Period $period): JsonResponse
    {
        $plan = $this->plan($request, $period);

        return $this->run('plan.agree', $period, fn () => $this->plans->agree($plan, $request->user()));
    }

    public function returnPlan(Request $request, Period $period): JsonResponse
    {
        $note = $request->validate(['note' => 'required|string|max:2000'])['note'];
        $plan = $this->plan($request, $period);

        return $this->run('plan.return', $period, fn () => $this->plans->returnToDraft($plan, $request->user(), $note));
    }

    public function progress(Request $request, Period $period, int $action): JsonResponse
    {
        $d = $request->validate(['status' => 'nullable|string|max:20', 'note' => 'nullable|string|max:1000']);
        $plan = $this->plan($request, $period);

        return $this->run('plan.progress', $period, fn () => $this->plans->updateProgress($plan, $request->user(), $action, $d['status'] ?? null, $d['note'] ?? null));
    }

    private function plan(Request $request, Period $period): ImprovementPlan
    {
        return ImprovementPlan::where('period_id', $period->id)->where('teacher_id', $request->user()->id)->firstOrFail();
    }

    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $fn();
        } catch (PlanForbiddenException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.{$action}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response()->json(['ok' => true]);
    }
}
