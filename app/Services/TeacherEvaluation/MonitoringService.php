<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MonitoringService
{
    private const OPEN = ['pending', 'in_progress'];

    public function overview(Period $period): array
    {
        $base = fn () => Task::where('period_id', $period->id);

        return [
            'counts' => $base()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')
                ->map(fn ($n) => (int) $n)->all(),
            'by_grade' => $base()->selectRaw("grade_level, COUNT(*) as total, SUM(status IN ('submitted','excused')) as done")
                ->groupBy('grade_level')->orderBy('grade_level')->get()
                ->map(fn ($r) => ['grade_level' => (int) $r->grade_level, 'total' => (int) $r->total, 'done' => (int) $r->done])->all(),
            'by_day' => $base()->where('status', 'submitted')->whereNotNull('submitted_on')
                ->selectRaw('submitted_on as day, COUNT(*) as n')->groupBy('submitted_on')->orderBy('submitted_on')->get()
                ->map(fn ($r) => ['day' => Carbon::parse($r->day)->toDateString(), 'count' => (int) $r->n])->all(),
        ];
    }

    public function matrix(Period $period): array
    {
        return DB::table('teacher_eval_tasks as t')
            ->join('users as u', 'u.id', '=', 't.teacher_id')
            ->join('subjects as s', 's.id', '=', 't.subject_id')
            ->leftJoin('sections as sec', 'sec.id', '=', 't.section_id')
            ->where('t.period_id', $period->id)
            ->groupBy('t.teacher_id', 't.subject_id', 't.section_id', 't.grade_level', 'u.name', 's.name', 'sec.sectionname')
            ->selectRaw("t.teacher_id, u.name as teacher, t.subject_id, s.name as subject, t.section_id, sec.sectionname as section,
                t.grade_level, COUNT(*) as total, SUM(t.status = 'submitted') as submitted,
                SUM(t.status = 'excused') as excused, SUM(t.status IN ('pending','in_progress')) as pending")
            ->orderBy('u.name')->orderBy('s.name')->get()
            ->map(fn ($r) => [
                'teacher_id' => (int) $r->teacher_id, 'teacher' => $r->teacher,
                'subject_id' => (int) $r->subject_id, 'subject' => $r->subject,
                'section_id' => $r->section_id ? (int) $r->section_id : null, 'section' => $r->section,
                'grade_level' => (int) $r->grade_level, 'total' => (int) $r->total,
                'submitted' => (int) $r->submitted, 'excused' => (int) $r->excused, 'pending' => (int) $r->pending,
            ])->all();
    }

    public function pendingStudents(Period $period): array
    {
        $rows = DB::table('teacher_eval_tasks as t')
            ->join('students as st', 'st.id', '=', 't.student_id')
            ->join('users as u', 'u.id', '=', 't.teacher_id')
            ->join('subjects as s', 's.id', '=', 't.subject_id')
            ->leftJoin('student_enrollments as se', function ($j) use ($period) {
                $j->on('se.student_id', '=', 't.student_id')
                    ->where('se.school_year_id', $period->school_year_id)->where('se.status', 'enrolled');
            })
            ->leftJoin('sections as hs', 'hs.id', '=', 'se.section_id')
            ->where('t.period_id', $period->id)->whereIn('t.status', self::OPEN)
            ->select('t.id as task_id', 't.student_id', 'st.firstname', 'st.lastname', 'st.pisaysystemID as pisay_id',
                't.grade_level', 'hs.sectionname as section', 'u.name as teacher', 's.name as subject', 't.status')
            ->orderBy('t.grade_level')->orderBy('hs.sectionname')->orderBy('st.lastname')->orderBy('st.firstname')
            ->get();

        return $rows->groupBy('student_id')->map(function ($group) {
            $first = $group->first();

            return [
                'student_id' => (int) $first->student_id,
                'name' => "{$first->lastname}, {$first->firstname}",
                'pisay_id' => $first->pisay_id,
                'grade_level' => (int) $first->grade_level,
                'section' => $first->section,
                'tasks' => $group->map(fn ($r) => [
                    'task_id' => (int) $r->task_id, 'teacher' => $r->teacher, 'subject' => $r->subject, 'status' => $r->status,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    public function excuse(Task $task, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('A reason is required to excuse an evaluation.');
        }
        $this->assertEditable($task);
        if ($task->status === 'submitted') {
            throw new \DomainException('A submitted evaluation cannot be excused.');
        }
        $task->update(['status' => 'excused', 'excuse_reason' => mb_substr($reason, 0, 255), 'draft' => null]);
    }

    public function unexcuse(Task $task): void
    {
        $this->assertEditable($task);
        if ($task->status !== 'excused') {
            throw new \DomainException('Only an excused evaluation can be restored.');
        }
        $task->update(['status' => 'pending', 'excuse_reason' => null]);
    }

    public function excuseStudent(Period $period, int $studentId, string $reason): int
    {
        $tasks = Task::where('period_id', $period->id)->where('student_id', $studentId)->whereIn('status', self::OPEN)->get();
        foreach ($tasks as $task) {
            $this->excuse($task, $reason);
        }

        return $tasks->count();
    }

    private function assertEditable(Task $task): void
    {
        $task->loadMissing('period');
        if ($task->period->status === 'finalized') {
            throw new \DomainException('Results are finalized; tasks can no longer be changed.');
        }
    }
}
