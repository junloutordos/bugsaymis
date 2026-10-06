<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\MonitoringService;
use App\Services\TeacherEvaluation\TaskGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherEvaluationMonitoringController extends Controller
{
    public function __construct(private MonitoringService $monitoring, private TaskGenerationService $tasks) {}

    public function data(Period $period): JsonResponse
    {
        return response()->json([
            'overview' => $this->monitoring->overview($period),
            'matrix' => $this->monitoring->matrix($period),
            'pending' => $this->monitoring->pendingStudents($period),
            'empty_assignments' => $this->tasks->emptyAssignments($period),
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
