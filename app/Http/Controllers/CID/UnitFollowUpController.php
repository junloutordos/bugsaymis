<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\FollowUpPresenter;
use App\Services\TeacherEvaluation\FollowUpService;
use App\Services\TeacherEvaluation\PlanForbiddenException;
use App\Services\TeacherEvaluation\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Route middleware only checks the plan permission; ownership (the plan's AUH) is enforced by PlanService. */
class UnitFollowUpController extends Controller
{
    public function __construct(private FollowUpPresenter $presenter, private PlanService $plans, private FollowUpService $followUp) {}

    public function show(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher); // 404 when the teacher has no follow-up in this period
        $viewer = $request->user();
        if (! $this->followUp->actsAsAuh($viewer, $plan->auh_id ? (int) $plan->auh_id : null) && ! $viewer->hasPermission('cid.teacher-eval.manage')) {
            return response()->json(['message' => 'This teacher is not in your unit.'], 403);
        }

        return response()->json($this->presenter->detail($period, $teacher, $request->user(), true));
    }

    public function storeAction(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);
        $data = $this->actionData($request);

        return $this->run('plan.action_add', $period, fn () => ['action' => $this->plans->addAction($plan, $request->user(), $data)->only('id')]);
    }

    public function updateAction(Request $request, Period $period, User $teacher, int $action): JsonResponse
    {
        $plan = $this->plan($period, $teacher);
        $data = $this->actionData($request);

        return $this->run('plan.action_update', $period, fn () => $this->plans->updateAction($plan, $request->user(), $action, $data));
    }

    public function destroyAction(Request $request, Period $period, User $teacher, int $action): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.action_remove', $period, fn () => $this->plans->removeAction($plan, $request->user(), $action));
    }

    public function send(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.send', $period, fn () => $this->plans->send($plan, $request->user()));
    }

    public function confirm(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.confirm', $period, fn () => $this->plans->confirm($plan, $request->user()));
    }

    public function returnPlan(Request $request, Period $period, User $teacher): JsonResponse
    {
        $note = $request->validate(['note' => 'required|string|max:2000'])['note'];
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.return', $period, fn () => $this->plans->returnToDraft($plan, $request->user(), $note));
    }

    public function complete(Request $request, Period $period, User $teacher): JsonResponse
    {
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.complete', $period, fn () => $this->plans->complete($plan, $request->user()));
    }

    public function progress(Request $request, Period $period, User $teacher, int $action): JsonResponse
    {
        $d = $request->validate(['status' => 'nullable|string|max:20', 'note' => 'nullable|string|max:1000']);
        $plan = $this->plan($period, $teacher);

        return $this->run('plan.progress', $period, fn () => $this->plans->updateProgress($plan, $request->user(), $action, $d['status'] ?? null, $d['note'] ?? null));
    }

    private function plan(Period $period, User $teacher): ImprovementPlan
    {
        return ImprovementPlan::where('period_id', $period->id)->where('teacher_id', $teacher->id)->firstOrFail();
    }

    private function actionData(Request $request): array
    {
        return $request->only(['focus', 'action', 'timeline', 'due_date', 'section_id']);
    }

    /** @param callable(): mixed $fn */
    private function run(string $action, Period $period, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (PlanForbiddenException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.{$action}", 'auditable_type' => Period::class, 'auditable_id' => $period->id]);

        return response()->json(['ok' => true] + (is_array($out) ? $out : []));
    }
}
