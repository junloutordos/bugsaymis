<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\LateGrant;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\TeacherEvaluation\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A late-evaluation window for one student in a FINALIZED period (a student who missed the deadline and CID agreed
 * to take their evaluation). The period stays finalized for everyone else; the student can only finish their own
 * pending tasks, and only while the affected teacher's result has not been released (a released result is frozen).
 */
class LateGrantService
{
    public const DEFAULT_DAYS = 3;
    public const MAX_DAYS = 14;

    private const OPEN = ['pending', 'in_progress'];

    public function grant(Period $period, int $studentId, string $reason, int $days, User $by): LateGrant
    {
        if ($period->status !== 'finalized') {
            throw new \DomainException('A late window is only for a finalized period. Before that, the student can still evaluate normally.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('A reason is required to allow a late evaluation.');
        }

        $tasks = Task::where('period_id', $period->id)->where('student_id', $studentId)->whereIn('status', self::OPEN)
            ->with(['teacher:id,name', 'subject:id,name'])->get();
        if ($tasks->isEmpty()) {
            throw new \DomainException('This student has no pending evaluations.');
        }

        $released = $tasks->filter(fn (Task $t) => $this->isReleased($t))
            ->map(fn (Task $t) => ($t->teacher?->name ?? 'Teacher').' — '.($t->subject?->name ?? 'Subject'))->unique()->values();
        if ($released->isNotEmpty()) {
            throw new \DomainException('These results are already released and can no longer change: '.$released->implode('; ').'.');
        }

        $days = max(1, min(self::MAX_DAYS, $days));

        return DB::transaction(function () use ($period, $studentId, $reason, $days, $by) {
            LateGrant::where('period_id', $period->id)->where('student_id', $studentId)->active()
                ->update(['revoked_at' => now(), 'revoked_by' => $by->id]);

            return LateGrant::create([
                'period_id' => $period->id, 'student_id' => $studentId, 'granted_by' => $by->id,
                'reason' => mb_substr($reason, 0, 255), 'expires_at' => now()->addDays($days)->endOfDay(),
            ]);
        });
    }

    public function revoke(LateGrant $grant, User $by): void
    {
        if ($grant->revoked_at === null) {
            $grant->update(['revoked_at' => now(), 'revoked_by' => $by->id]);
        }
    }

    public function activeFor(int $periodId, int $studentId): ?LateGrant
    {
        return LateGrant::where('period_id', $periodId)->where('student_id', $studentId)->active()->latest('id')->first();
    }

    /** The finalized period a student currently has an active window in, if any. */
    public function periodForStudent(int $studentId): ?Period
    {
        $grant = LateGrant::where('student_id', $studentId)->active()->latest('id')->first();

        return $grant ? Period::where('status', 'finalized')->find($grant->period_id) : null;
    }

    /** May this task still be written in a finalized period? Needs an active window and an unreleased result. */
    public function canWrite(Task $task, Period $period): bool
    {
        return $period->status === 'finalized'
            && $this->activeFor($period->id, (int) $task->student_id) !== null
            && ! $this->isReleased($task);
    }

    /** @return list<array<string,mixed>> windows still running (or just ended) for the Monitoring tab */
    public function listing(Period $period): array
    {
        return LateGrant::where('period_id', $period->id)->whereNull('revoked_at')->with('grantedBy:id,name')->latest('id')->get()
            ->map(function (LateGrant $g) use ($period) {
                $student = DB::table('students')->where('id', $g->student_id)->first(['firstname', 'lastname', 'pisaysystemID']);

                return [
                    'id' => $g->id,
                    'student_id' => $g->student_id,
                    'name' => $student ? "{$student->lastname}, {$student->firstname}" : 'Student #'.$g->student_id,
                    'pisay_id' => $student->pisaysystemID ?? null,
                    'reason' => $g->reason,
                    'expires_at' => $g->expires_at->toIso8601String(),
                    'expired' => $g->expires_at->isPast(),
                    'granted_by' => $g->grantedBy?->name,
                    'pending' => Task::where('period_id', $period->id)->where('student_id', $g->student_id)->whereIn('status', self::OPEN)->count(),
                ];
            })->all();
    }

    private function isReleased(Task $task): bool
    {
        return Result::where('period_id', $task->period_id)->where('teacher_id', $task->teacher_id)
            ->where('subject_id', $task->subject_id)->where('grade_level', $task->grade_level)
            ->whereNotNull('released_at')->exists();
    }
}
