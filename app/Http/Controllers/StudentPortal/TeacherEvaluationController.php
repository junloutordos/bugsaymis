<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\TeacherEvaluation\CampusAccess;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationController extends Controller
{
    public function __construct(private StudentEvaluationService $service, private CampusAccess $campus) {}

    private function studentId(): int
    {
        $id = Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');
        abort_unless($id, 403);

        return (int) $id;
    }

    public function index(Request $request)
    {
        $studentId = $this->studentId();
        $period = $this->service->periodFor($studentId);

        return Inertia::render('StudentPortal/TeacherEvaluation/Index', [
            'campus_blocked' => ! $this->campus->allows($request, $period),
            'period' => $period ? [
                'id' => $period->id, 'name' => $period->name,
                'opens_on' => $period->opens_on?->toDateString(), 'closes_on' => $period->closes_on?->toDateString(),
            ] : null,
            'tasks' => $period
                ? $this->service->tasksFor($studentId, $period)->map(fn ($t) => [
                    'id' => $t->id, 'teacher' => $t->teacher?->name, 'subject' => $t->subject?->name, 'status' => $t->status,
                ])->values()
                : [],
        ]);
    }

    public function briefing(Request $request)
    {
        $period = $this->service->periodFor($this->studentId());
        if (! $period) {
            return redirect()->route('student-portal.teacher-evaluations.index');
        }

        $task = $request->integer('task') ?: null;
        if ($this->service->acknowledged($this->studentId(), $period)) {
            return $this->afterBriefing($task);
        }

        return Inertia::render('StudentPortal/TeacherEvaluation/Briefing', [
            'period' => ['name' => $period->name],
            'scale' => config('teacher_evaluation.scale'),
            'task' => $task,
        ]);
    }

    public function accept(Request $request)
    {
        $request->validate(['agree' => 'accepted', 'task' => 'nullable|integer']);

        $period = $this->service->periodFor($this->studentId());
        abort_unless($period, 404);
        $this->service->acknowledge($this->studentId(), $period);

        return $this->afterBriefing($request->integer('task') ?: null);
    }

    private function afterBriefing(?int $task)
    {
        return $task
            ? redirect()->route('student-portal.teacher-evaluations.show', $task)
            : redirect()->route('student-portal.teacher-evaluations.index');
    }

    public function show(int $task)
    {
        $studentId = $this->studentId();
        $model = $this->service->taskFor($studentId, $task);
        if (! $this->service->acknowledged($studentId, $model->period)) {
            return redirect()->route('student-portal.teacher-evaluations.briefing', ['task' => $model->id]);
        }
        if (! $this->service->isWorkable($model->period, $studentId) || $model->isDone()) {
            return redirect()->route('student-portal.teacher-evaluations.index');
        }

        return Inertia::render('StudentPortal/TeacherEvaluation/Form', [
            'task' => ['id' => $model->id, 'teacher' => $model->teacher?->name, 'subject' => $model->subject?->name, 'status' => $model->status],
            'period' => ['name' => $model->period->name],
            'form' => $this->service->formPayload($model->period),
            'scale' => config('teacher_evaluation.scale'),
            'draft' => [
                'answers' => (object) ($model->draft['answers'] ?? []),
                'strengths' => $model->draft['strengths'] ?? '',
                'suggestions' => $model->draft['suggestions'] ?? '',
            ],
        ]);
    }

    public function draft(Request $request, int $task): JsonResponse
    {
        $data = $this->validated($request);
        $this->service->saveDraft($this->acknowledgedTask($task), $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function submit(Request $request, int $task): JsonResponse
    {
        $data = $this->validated($request);
        $this->service->submit($this->acknowledgedTask($task), $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    private function acknowledgedTask(int $task)
    {
        $studentId = $this->studentId();
        $model = $this->service->taskFor($studentId, $task);
        abort_unless($this->service->acknowledged($studentId, $model->period), 403, 'Please read and accept the evaluation briefing first.');

        return $model;
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'answers' => 'nullable|array',
            'answers.*' => 'nullable|integer|between:1,5',
            'strengths' => 'nullable|string|max:2000',
            'suggestions' => 'nullable|string|max:2000',
        ]);
    }
}
