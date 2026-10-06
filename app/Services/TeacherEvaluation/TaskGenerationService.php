<?php

namespace App\Services\TeacherEvaluation;

use App\Models\FacultyLoading\LoadAssignment;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TaskGenerationService
{
    private const OPEN_STATUSES = ['pending', 'in_progress'];

    /** @return array{created:int, removed:int, updated:int} */
    public function generate(Period $period): array
    {
        $assignments = LoadAssignment::query()
            ->where('assignment_type', 'teaching')
            ->where('academic_term_id', $period->academic_term_id)
            ->whereNotNull('subject_id')
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->with(['subject:id,subject_type', 'section:id,sectionname,levelid'])
            ->get();

        $desired = [];
        $claimed = []; // one task per student x teacher x subject, even if two loads' rosters overlap
        foreach ($assignments as $a) {
            foreach ($this->roster($a, $period) as $row) {
                $owner = $row->student_id.'|'.$a->user_id.'|'.$a->subject_id;
                if (isset($claimed[$owner])) {
                    continue;
                }
                $claimed[$owner] = true;
                $desired[$row->student_id.'|'.$a->id] = [
                    'period_id' => $period->id,
                    'student_id' => (int) $row->student_id,
                    'load_assignment_id' => $a->id,
                    'teacher_id' => $a->user_id,
                    'subject_id' => $a->subject_id,
                    'section_id' => $a->section_id,
                    'grade_level' => (int) $row->grade_level,
                    'status' => 'pending',
                ];
            }
        }

        $existing = Task::where('period_id', $period->id)
            ->get(['id', 'student_id', 'load_assignment_id', 'teacher_id', 'subject_id', 'section_id', 'status'])
            ->keyBy(fn ($t) => $t->student_id.'|'.$t->load_assignment_id);

        $created = 0;
        foreach (array_chunk(array_values(array_diff_key($desired, $existing->all())), 500) as $chunk) {
            Task::insert($chunk);
            $created += count($chunk);
        }

        $stale = $existing->diffKeys($desired)->filter(fn ($t) => in_array($t->status, self::OPEN_STATUSES, true));
        $removed = $stale->count();
        foreach ($stale->pluck('id')->chunk(500) as $ids) {
            Task::whereIn('id', $ids)->delete();
        }

        $updated = 0;
        foreach ($existing->intersectByKeys($desired) as $key => $task) {
            $want = $desired[$key];
            $moved = (int) $task->teacher_id !== (int) $want['teacher_id']
                || (int) $task->subject_id !== (int) $want['subject_id']
                || (int) ($task->section_id ?? 0) !== (int) ($want['section_id'] ?? 0);
            if ($moved && in_array($task->status, self::OPEN_STATUSES, true)) {
                // Ratings typed for the previous teacher must never be submitted against the new one.
                Task::whereKey($task->id)->update([
                    'teacher_id' => $want['teacher_id'],
                    'subject_id' => $want['subject_id'],
                    'section_id' => $want['section_id'],
                    'status' => 'pending',
                    'draft' => null,
                ]);
                $updated++;
            }
        }

        return compact('created', 'removed', 'updated');
    }

    /**
     * Teaching loads that produced no tasks (typically an elective / science-core class whose
     * class-record roster is empty). Surfaced in Monitoring so the CID can chase the roster.
     *
     * @return array<int, array{teacher:?string, subject:?string, section:?string}>
     */
    public function emptyAssignments(Period $period): array
    {
        $withTasks = Task::where('period_id', $period->id)->whereNotNull('load_assignment_id')
            ->distinct()->pluck('load_assignment_id')->all();

        return LoadAssignment::query()
            ->where('assignment_type', 'teaching')->where('academic_term_id', $period->academic_term_id)
            ->whereNotNull('subject_id')->whereNotNull('user_id')
            ->whereNotIn('id', $withTasks)
            ->with(['faculty:id,name', 'subject:id,name', 'section:id,sectionname'])->get()
            ->map(fn ($a) => ['teacher' => $a->faculty?->name, 'subject' => $a->subject?->name, 'section' => $a->section?->sectionname])
            ->sortBy(fn ($r) => ($r['teacher'] ?? '').'|'.($r['subject'] ?? ''))->values()->all();
    }

    private function roster(LoadAssignment $a, Period $period): Collection
    {
        $query = DB::table('student_enrollments as se')
            ->where('se.school_year_id', $period->school_year_id)
            ->where('se.status', 'enrolled');

        if ($this->isCrossSection($a)) {
            // Electives / science-core: the teacher's own class-record roster is the source of truth.
            // Science Core has parallel classes of one subject (synthetic SCI-<code>-<n> sections), so when the
            // load has a section the class record must be that section's; only a legacy record whose
            // section_id is still NULL (pre-backfill electives) matches on subject + teacher alone.
            $query->whereIn('se.student_id', function ($sub) use ($a, $period) {
                $sub->select('crs.student_id')
                    ->from('class_record_students as crs')
                    ->join('class_record_quarters as crq', 'crq.id', '=', 'crs.class_record_quarter_id')
                    ->join('class_records as cr', 'cr.id', '=', 'crq.class_record_id')
                    ->where('cr.subject_id', $a->subject_id)
                    ->where('cr.teacher_id', $a->user_id)
                    ->where('cr.school_year_id', $period->school_year_id)
                    ->when($a->section_id, fn ($q) => $q->where(
                        fn ($w) => $w->where('cr.section_id', $a->section_id)->orWhereNull('cr.section_id')
                    ))
                    ->where('crs.is_active', true)
                    ->whereNotNull('crs.student_id');
            });
        } elseif ($a->section_id) {
            $query->where('se.section_id', $a->section_id);
        } else {
            return collect();
        }

        return $query->select('se.student_id', 'se.grade_level')->distinct()->get();
    }

    private function isCrossSection(LoadAssignment $a): bool
    {
        $name = (string) ($a->section?->sectionname ?? '');

        return in_array($a->subject?->subject_type, ['elective', 'science_core'], true)
            || str_starts_with($name, 'ELEC-')
            || str_starts_with($name, 'SCI-');
    }
}
