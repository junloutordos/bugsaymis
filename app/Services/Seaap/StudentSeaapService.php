<?php

namespace App\Services\Seaap;

use App\Models\Seaap\Period;
use App\Models\Seaap\Response;
use App\Models\Seaap\Task;
use App\Services\HR\NetworkTrustService;
use App\Services\StudentClearance\StudentClearanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentSeaapService
{
    public const MAX_COMMENT = 2000;

    public function __construct(private NetworkTrustService $network, private StudentClearanceService $clearances) {}

    public function openPeriod(): ?Period
    {
        return Period::where('status', 'open')->first();
    }

    /** The student's evaluation in the open period, if they belong to a club. */
    public function taskFor(int $studentId): ?Task
    {
        return ($period = $this->openPeriod())
            ? Task::where('period_id', $period->id)->where('student_id', $studentId)
                ->with(['period', 'adviser:id,name', 'cycle.program:id,name'])->first()
            : null;
    }

    /** @return array{period:string, closes_on:?string, adviser:?string, club:?string, pending:int, started:bool}|null */
    public function card(int $studentId): ?array
    {
        $task = $this->taskFor($studentId);

        return $task ? [
            'period' => $task->period->name,
            'closes_on' => $task->period->closes_on?->toDateString(),
            'adviser' => $task->adviser?->name,
            'club' => $task->cycle?->program?->name,
            'pending' => $task->status === 'submitted' ? 0 : 1,
            'started' => $task->status === 'in_progress',
        ] : null;
    }

    /** Same rule as teacher evaluation: answered on the campus network so nobody at home answers for the student. */
    public function onAllowedNetwork(Request $request, Period $period): bool
    {
        return ! $period->campus_only
            || in_array($this->network->resolve($request->server('REMOTE_ADDR'))['status'], ['trusted', 'unconfigured'], true);
    }

    public function acknowledge(Task $task): void
    {
        $task->update(['acknowledged' => true]);
    }

    public function saveDraft(Task $task, array $answers, ?string $strengths, ?string $suggestions): void
    {
        $this->write($task, function (Task $locked) use ($answers, $strengths, $suggestions) {
            $draft = $locked->draft ?? [];
            $locked->update(['status' => 'in_progress', 'draft' => [
                'answers' => $this->clean($answers) + ($draft['answers'] ?? []),
                'strengths' => $strengths !== null ? $this->text($strengths) : ($draft['strengths'] ?? ''),
                'suggestions' => $suggestions !== null ? $this->text($suggestions) : ($draft['suggestions'] ?? ''),
            ]]);
        });
    }

    public function submit(Task $task, array $answers, ?string $strengths, ?string $suggestions): void
    {
        $this->write($task, function (Task $locked) use ($answers, $strengths, $suggestions) {
            $answers = $this->clean($answers) + ($locked->draft['answers'] ?? []);
            abort_if(array_diff_key(config('seaap.items'), $answers) !== [], 422, 'Please rate every item before submitting.');
            $strengths = $this->text($strengths ?? $locked->draft['strengths'] ?? '');
            $suggestions = $this->text($suggestions ?? $locked->draft['suggestions'] ?? '');
            abort_if($strengths === '' || $suggestions === '', 422, 'Please answer both questions before submitting.');
            ksort($answers);

            Response::create([
                'period_id' => $locked->period_id,
                'alp_program_cycle_id' => $locked->alp_program_cycle_id,
                'adviser_id' => $locked->adviser_id,
                'answers' => $answers,
                'strengths' => $strengths,
                'suggestions' => $suggestions,
            ]);
            $locked->update(['status' => 'submitted', 'draft' => null, 'submitted_on' => now()->toDateString()]);
            $this->clearances->refreshClubEvaluationHold($locked->period->school_year_id, (int) $locked->student_id);
        });
    }

    /** Row-locked so two taps on Submit cannot file two responses. */
    private function write(Task $task, callable $change): void
    {
        DB::transaction(function () use ($task, $change) {
            $locked = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();
            abort_unless(Period::whereKey($locked->period_id)->value('status') === 'open', 403, 'This evaluation is closed.');
            abort_if($locked->status === 'submitted', 409, 'You have already submitted this evaluation.');
            abort_unless($locked->acknowledged, 403, 'Please read and accept the data privacy notice first.');
            $change($locked);
        });
    }

    /** @return array<int,int> item number => score */
    private function clean(array $answers): array
    {
        $out = [];
        foreach ($answers as $item => $score) {
            abort_unless(config("seaap.items.{$item}") && is_numeric($score) && (int) $score >= 1 && (int) $score <= 5, 422, 'Invalid rating.');
            $out[(int) $item] = (int) $score;
        }

        return $out;
    }

    private function text(string $text): string
    {
        return mb_substr(trim($text), 0, self::MAX_COMMENT);
    }
}
