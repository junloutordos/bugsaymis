<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Acknowledgement;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Response;
use App\Models\TeacherEvaluation\ResponseItem;
use App\Models\TeacherEvaluation\Section;
use App\Models\TeacherEvaluation\Task;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StudentEvaluationService
{
    private const MAX_COMMENT = 2000;

    public function __construct(private LateGrantService $late, private ResultService $results) {}

    public function openPeriod(): ?Period
    {
        return Period::where('status', 'open')->first();
    }

    /** The period this student works in: the open one, else a finalized one they hold an active late window for. */
    public function periodFor(int $studentId): ?Period
    {
        return $this->openPeriod() ?? $this->late->periodForStudent($studentId);
    }

    /** May this student still write evaluations in $period right now? */
    public function isWorkable(Period $period, int $studentId): bool
    {
        return $period->status === 'open'
            || ($period->status === 'finalized' && $this->late->activeFor($period->id, $studentId) !== null);
    }

    public function acknowledged(int $studentId, Period $period): bool
    {
        return Acknowledgement::where('period_id', $period->id)->where('student_id', $studentId)->exists();
    }

    public function acknowledge(int $studentId, Period $period): void
    {
        Acknowledgement::firstOrCreate(
            ['period_id' => $period->id, 'student_id' => $studentId],
            ['accepted_at' => now()],
        );
    }

    public function tasksFor(int $studentId, Period $period): Collection
    {
        return Task::where('period_id', $period->id)->where('student_id', $studentId)
            ->with(['teacher:id,name', 'subject:id,name'])->get()
            ->sortBy(fn ($t) => $t->subject?->name)->values();
    }

    public function taskFor(int $studentId, int $taskId): Task
    {
        return Task::where('student_id', $studentId)->with(['period', 'teacher:id,name', 'subject:id,name'])->findOrFail($taskId);
    }

    public function formPayload(Period $period): array
    {
        return [
            'sections' => Section::where('form_id', $period->form_id)->orderBy('sort_order')->with('items')->get()
                ->map(fn ($s) => [
                    'id' => $s->id, 'number' => $s->number, 'title' => $s->title,
                    'items' => $s->items->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'text' => $i->text])->values(),
                ])->values()->all(),
        ];
    }

    public function saveDraft(Task $task, array $answers, ?string $strengths, ?string $suggestions): void
    {
        DB::transaction(function () use ($task, $answers, $strengths, $suggestions) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $period = Period::findOrFail($locked->period_id);
            $this->assertWritable($locked, $period);

            $draft = $locked->draft ?? [];
            $merged = $this->cleanAnswers($period, $draft['answers'] ?? []) + [];
            foreach ($this->cleanAnswers($period, $answers) as $itemId => $score) {
                $merged[$itemId] = $score;
            }

            $locked->update([
                'status' => 'in_progress',
                'draft' => [
                    'answers' => $merged,
                    'strengths' => $strengths !== null ? $this->cleanText($strengths) : ($draft['strengths'] ?? null),
                    'suggestions' => $suggestions !== null ? $this->cleanText($suggestions) : ($draft['suggestions'] ?? null),
                ],
            ]);
        });
    }

    public function submit(Task $task, array $answers, ?string $strengths, ?string $suggestions): void
    {
        DB::transaction(function () use ($task, $answers, $strengths, $suggestions) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $period = Period::findOrFail($locked->period_id);
            $this->assertWritable($locked, $period);

            $draft = $locked->draft ?? [];
            $merged = $this->cleanAnswers($period, $draft['answers'] ?? []);
            foreach ($this->cleanAnswers($period, $answers) as $itemId => $score) {
                $merged[$itemId] = $score;
            }
            if (array_diff($this->itemIds($period), array_keys($merged))) {
                abort(422, 'Please rate every item before submitting.');
            }

            $response = Response::create([
                'period_id' => $locked->period_id,
                'teacher_id' => $locked->teacher_id,
                'subject_id' => $locked->subject_id,
                'section_id' => $locked->section_id,
                'grade_level' => $locked->grade_level,
                'strengths' => $this->cleanText($strengths ?? ($draft['strengths'] ?? null)),
                'suggestions' => $this->cleanText($suggestions ?? ($draft['suggestions'] ?? null)),
            ]);
            ResponseItem::insert(collect($merged)->map(fn ($score, $itemId) => [
                'response_id' => $response->id, 'item_id' => $itemId, 'score' => $score,
            ])->values()->all());

            $locked->update(['status' => 'submitted', 'draft' => null, 'submitted_on' => now()->toDateString()]);

            // A late evaluation in a finalized period: refresh just this teacher's result (the rest stay as finalized).
            if ($period->status === 'finalized') {
                $this->results->recomputeGroup($period, (int) $locked->teacher_id, (int) $locked->subject_id, (int) $locked->grade_level);
                AuditLogger::log([
                    'action' => 'teacher_eval.late_submit', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
                    'new_values' => ['task_id' => $locked->id],
                ]);
            }
        });
    }

    /** @return array{period:string, pending:int, total:int}|null */
    public function dashboardCard(int $studentId): ?array
    {
        $period = $this->periodFor($studentId);
        if (! $period) {
            return null;
        }
        $tasks = $this->tasksFor($studentId, $period);
        if ($tasks->isEmpty()) {
            return null;
        }

        return [
            'period' => $period->name,
            'pending' => $tasks->whereIn('status', ['pending', 'in_progress'])->count(),
            'total' => $tasks->count(),
        ];
    }

    private function assertWritable(Task $task, Period $period): void
    {
        abort_unless($period->status === 'open' || $this->late->canWrite($task, $period), 403, 'This evaluation period is closed.');
        abort_if(in_array($task->status, ['submitted', 'excused'], true), 409, 'This evaluation is already complete.');
    }

    /** @return int[] */
    private function itemIds(Period $period): array
    {
        return Item::whereIn('section_id', Section::where('form_id', $period->form_id)->pluck('id'))->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int,int> item_id => score; aborts 422 on an unknown item or an out-of-range score */
    private function cleanAnswers(Period $period, array $answers): array
    {
        $allowed = array_flip($this->itemIds($period));
        $out = [];
        foreach ($answers as $itemId => $score) {
            $itemId = (int) $itemId;
            if (! isset($allowed[$itemId]) || ! is_numeric($score) || (int) $score < 1 || (int) $score > 5) {
                abort(422, 'Invalid rating.');
            }
            $out[$itemId] = (int) $score;
        }

        return $out;
    }

    private function cleanText(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, self::MAX_COMMENT);
    }
}
