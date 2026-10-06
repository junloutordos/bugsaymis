<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Services\TeacherEvaluation\StudentEvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationController extends Controller
{
    public function __construct(private StudentEvaluationService $service) {}

    private function studentId(): int
    {
        $id = Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');
        abort_unless($id, 403);

        return (int) $id;
    }

    public function index()
    {
        $studentId = $this->studentId();
        $period = $this->service->openPeriod();

        return Inertia::render('StudentPortal/TeacherEvaluation/Index', [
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

    public function show(int $task)
    {
        $model = $this->service->taskFor($this->studentId(), $task);
        if ($model->period->status !== 'open' || $model->isDone()) {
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
        $this->service->saveDraft($this->service->taskFor($this->studentId(), $task), $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function submit(Request $request, int $task): JsonResponse
    {
        $data = $this->validated($request);
        $this->service->submit($this->service->taskFor($this->studentId(), $task), $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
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
