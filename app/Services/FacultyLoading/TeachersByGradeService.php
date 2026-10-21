<?php

namespace App\Services\FacultyLoading;

use App\Models\FacultyLoading\LoadAssignment;

class TeachersByGradeService
{
    /**
     * Teaching assignments of a term, grouped by the section's grade level.
     *
     * @return array<int, array{grade:int, teachers:array<int, array{id:int, name:string, subjects:array<int, array{name:string, sections:array<int,string>}>}>}>
     */
    public function build(int $termId, ?int $grade = null, ?string $search = null): array
    {
        $assignments = LoadAssignment::query()
            ->where('assignment_type', 'teaching')
            ->where('academic_term_id', $termId)
            ->whereNotNull('subject_id')
            ->whereNotNull('section_id')
            ->when($search, fn ($q) => $q->whereHas('faculty', fn ($u) => $u->where('name', 'like', "%{$search}%")))
            ->with(['faculty:id,name', 'subject:id,name', 'section:id,levelid,sectionname'])
            ->get()
            ->filter(fn ($a) => $a->faculty && $a->subject && $a->section)
            ->filter(fn ($a) => ! $grade || (int) $a->section->levelid === $grade);

        $byGrade = [];
        foreach ($assignments as $a) {
            $g = (int) $a->section->levelid;
            $byGrade[$g][$a->user_id]['name'] = $a->faculty->name;
            $byGrade[$g][$a->user_id]['subjects'][$a->subject->name][] = $a->section->sectionname;
        }

        ksort($byGrade);

        $out = [];
        foreach ($byGrade as $g => $teachers) {
            $rows = [];
            foreach ($teachers as $id => $t) {
                ksort($t['subjects'], SORT_NATURAL | SORT_FLAG_CASE);
                $subjects = [];
                foreach ($t['subjects'] as $name => $sections) {
                    $sections = array_values(array_unique($sections));
                    sort($sections, SORT_NATURAL | SORT_FLAG_CASE);
                    $subjects[] = ['name' => $name, 'sections' => $sections];
                }
                $rows[] = ['id' => (int) $id, 'name' => $t['name'], 'subjects' => $subjects];
            }
            usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            $out[] = ['grade' => $g, 'teachers' => $rows];
        }

        return $out;
    }
}
