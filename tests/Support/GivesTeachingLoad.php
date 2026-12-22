<?php

namespace Tests\Support;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\User;

/** Creating or joining a class record needs the subject in the teacher's load. */
trait GivesTeachingLoad
{
    protected function giveTeachingLoad(User $teacher, int $subjectId, ?int $sectionId, int $schoolYearId, string $termType = '1st_semester'): void
    {
        $term = AcademicTerm::firstOrCreate(
            ['school_year_id' => $schoolYearId, 'term_type' => $termType],
            ['name' => $termType === '1st_semester' ? '1st Semester' : '2nd Semester', 'start_date' => '2026-08-01', 'end_date' => '2026-12-31', 'is_current' => true],
        );
        $load = FacultyLoad::firstOrCreate(['user_id' => $teacher->id, 'school_year_id' => $schoolYearId, 'academic_term_id' => $term->id]);
        LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $teacher->id, 'school_year_id' => $schoolYearId, 'academic_term_id' => $term->id,
            'assignment_type' => 'teaching', 'subject_id' => $subjectId, 'section_id' => $sectionId, 'load_units' => 3,
        ]);
    }
}
