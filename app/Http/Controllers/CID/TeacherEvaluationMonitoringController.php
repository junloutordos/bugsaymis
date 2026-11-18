<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\LateGrant;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\LateGrantService;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\TaskGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherEvaluationMonitoringController extends Controller
{
    public function __construct(private MonitoringService $monitoring, private TaskGenerationService $tasks, private LateGrantService $late) {}

    public function data(Period $period): JsonResponse
    {
        return response()->json([
            'overview' => $this->monitoring->overview($period),
            'matrix' => $this->monitoring->matrix($period),
            'pending' => $this->monitoring->pendingStudents($period),
            'empty_assignments' => $this->tasks->emptyAssignments($period),
            'late_grants' => $this->late->listing($period),
        ]);
    }

    public function excuse(Request $request, Period $period, Task $task): JsonResponse
    {
        abort_unless($task->period_id === $period->id, 404);
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return $this->run('excuse', $period, fn () => $this->monitoring->excuse($task, $reason), ['task_id' => $task->id]);
    }

    public function unexcuse(Period $period, Task $task): JsonResponse
    {
        abort_unless($task->period_id === $period->id, 404);

        return $this->run('unexcuse', $period, fn () => $this->monitoring->unexcuse($task), ['task_id' => $task->id]);
    }

    public function excuseStudent(Request $request, Period $period, int $student): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];

        return $this->run('excuse_student', $period, fn () => $this->monitoring->excuseStudent($period, $student, $reason), ['student_id' => $student]);
    }

    /** Let one student finish their pending evaluations in a finalized period (see LateGrantService). */
    public function grantLate(Request $request, Period $period, int $student): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|max:255',
            'days' => 'nullable|integer|between:1,'.LateGrantService::MAX_DAYS,
        ]);

        return $this->run('late_grant', $period, fn () => $this->late->grant(
            $period, $student, $data['reason'], (int) ($data['days'] ?? LateGrantService::DEFAULT_DAYS), $request->user(),
        ), ['student_id' => $student, 'days' => (int) ($data['days'] ?? LateGrantService::DEFAULT_DAYS), 'reason' => $data['reason']]);
    }

    public function revokeLate(Request $request, Period $period, LateGrant $grant): JsonResponse
    {
        abort_unless($grant->period_id === $period->id, 404);

        return $this->run('late_revoke', $period, fn () => $this->late->revoke($grant, $request->user()), ['student_id' => $grant->student_id]);
    }

    private function run(string $action, Period $period, callable $fn, array $meta): JsonResponse
    {
        try {
            $fn();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log([
            'action' => "teacher_eval.monitoring.{$action}", 'auditable_type' => Period::class,
            'auditable_id' => $period->id, 'new_values' => $meta,
        ]);

        return response()->json(['ok' => true]);
    }
}
