<?php

namespace App\Http\Controllers\StudentPortal;

use App\Http\Controllers\Controller;
use App\Models\Seaap\Task;
use App\Models\Student;
use App\Services\Seaap\StudentSeaapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** SWR-2026-0078: a club member's evaluation of their ALP adviser. */
class SeaapController extends Controller
{
    private const OFF_CAMPUS = 'The ALP adviser evaluation can only be answered while connected to the campus network.';

    public function __construct(private StudentSeaapService $service) {}

    public function index(Request $request)
    {
        $task = $this->service->taskFor($this->studentId());
        $blocked = $task && ! $this->service->onAllowedNetwork($request, $task->period);
        // Someone viewing the portal as the student must not read what the student has typed.
        $draft = $task && ! $blocked && ! $this->impersonated() ? ($task->draft ?? []) : [];

        return Inertia::render('StudentPortal/Seaap', [
            'task' => $task ? [
                'id' => $task->id, 'adviser' => $task->adviser?->name, 'club' => $task->cycle?->program?->name,
                'status' => $task->status, 'acknowledged' => $task->acknowledged,
                'submitted_on' => $task->submitted_on?->toDateString(),
            ] : null,
            'period' => $task ? ['name' => $task->period->name, 'closes_on' => $task->period->closes_on?->toDateString()] : null,
            'instrument' => collect(config('seaap'))->only(['intro', 'request', 'privacy', 'scale', 'dimensions', 'items', 'questions']),
            'draft' => [
                'answers' => (object) ($draft['answers'] ?? []),
                'strengths' => $draft['strengths'] ?? '',
                'suggestions' => $draft['suggestions'] ?? '',
            ],
            'campus_blocked' => $blocked,
            'read_only' => $this->impersonated(),
        ]);
    }

    public function accept(Request $request)
    {
        $request->validate(['agree' => 'accepted']);
        $task = $this->service->taskFor($this->studentId());
        abort_unless($task, 404);
        $this->assertMayAnswer($request, $task);
        $this->service->acknowledge($task);

        return redirect()->route('student-portal.alp-evaluation.index');
    }

    public function draft(Request $request, int $task): JsonResponse
    {
        [$model, $data] = $this->writable($request, $task);
        $this->service->saveDraft($model, $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function submit(Request $request, int $task): JsonResponse
    {
        [$model, $data] = $this->writable($request, $task);
        $this->service->submit($model, $data['answers'] ?? [], $data['strengths'] ?? null, $data['suggestions'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** @return array{0: Task, 1: array} */
    private function writable(Request $request, int $taskId): array
    {
        $task = $this->service->taskFor($this->studentId());
        abort_unless($task && $task->id === $taskId, 404);
        $this->assertMayAnswer($request, $task);

        return [$task, $request->validate([
            'answers' => 'nullable|array',
            'answers.*' => 'nullable|integer|between:1,5',
            'strengths' => 'nullable|string|max:'.StudentSeaapService::MAX_COMMENT,
            'suggestions' => 'nullable|string|max:'.StudentSeaapService::MAX_COMMENT,
        ])];
    }

    private function assertMayAnswer(Request $request, Task $task): void
    {
        abort_if($this->impersonated(), 403, 'Only the student can answer this evaluation.');
        abort_unless($this->service->onAllowedNetwork($request, $task->period), 403, self::OFF_CAMPUS);
    }

    private function impersonated(): bool
    {
        return session()->has('student_impersonated_by');
    }

    private function studentId(): int
    {
        $id = Student::where('pisaysystemID', session('student_pisaysystemID'))->value('id');
        abort_unless($id, 403);

        return (int) $id;
    }
}
