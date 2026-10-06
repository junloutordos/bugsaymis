<?php

namespace Tests\Support;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Registrar\StudentEnrollment;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait CreatesTeacherEvaluationFixtures
{
    protected function sy(): SchoolYear
    {
        return SchoolYear::firstOrCreate(['name' => '2025-2026'], [
            'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active',
        ]);
    }

    protected function term(): AcademicTerm
    {
        return AcademicTerm::firstOrCreate(
            ['school_year_id' => $this->sy()->id, 'term_type' => '2nd_semester'],
            ['name' => '2nd Semester', 'start_date' => '2026-01-05', 'end_date' => '2026-05-30', 'is_current' => true],
        );
    }

    protected function form(): Form
    {
        return Form::where('code', 'PSHS-00-F-CID-17')->firstOrFail();
    }

    protected function section(string $name = 'Emerald', int $level = 10): Section
    {
        return Section::create([
            'levelid' => $level, 'sectionname' => $name, 'syid' => $this->sy()->id,
            'school_year_id' => $this->sy()->id, 'is_active' => true,
        ]);
    }

    protected function subject(string $name = 'STEM Research 1', string $type = 'lecture', int $grade = 10): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy()->id, 'code' => strtoupper(substr(md5($name.$grade), 0, 6)), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => $type,
            'grade_level' => $grade, 'sessions_per_week' => 4, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    protected function teacher(string $name = 'Mary Ann Ganzon'): User
    {
        return User::factory()->create(['name' => $name, 'status' => 'active', 'account_type' => 'employee']);
    }

    protected function teach(User $teacher, Subject $subject, Section $section): LoadAssignment
    {
        $load = FacultyLoad::firstOrCreate(
            ['user_id' => $teacher->id, 'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id],
            ['teaching_units' => 3, 'total_units' => 3, 'full_load_threshold' => 18, 'load_status' => 'underload'],
        );

        return LoadAssignment::create([
            'faculty_load_id' => $load->id, 'user_id' => $teacher->id,
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'assignment_type' => 'teaching', 'subject_id' => $subject->id, 'section_id' => $section->id, 'load_units' => 3,
        ]);
    }

    /** @return int[] student ids */
    protected function enroll(Section $section, int $count, string $status = 'enrolled'): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            // `students` is MyISAM (not rolled back between tests), so derive the next id from the table itself.
            $id = max(700000, (int) DB::table('students')->max('id')) + 1;
            DB::table('students')->insert(['id' => $id, 'pisaysystemID' => "PS{$id}", 'firstname' => "First{$id}", 'lastname' => "Last{$id}"]);
            StudentEnrollment::create([
                'student_id' => $id, 'school_year_id' => $this->sy()->id, 'section_id' => $section->id,
                'grade_level' => $section->levelid, 'status' => $status, 'enrollment_date' => now()->toDateString(),
            ]);
            $ids[] = $id;
        }

        return $ids;
    }

    protected function period(string $status = 'draft'): Period
    {
        return Period::create([
            'school_year_id' => $this->sy()->id, 'academic_term_id' => $this->term()->id,
            'form_id' => $this->form()->id, 'name' => '2nd Semester Evaluation', 'status' => $status,
            'opens_on' => '2026-03-09', 'closes_on' => '2026-03-11',
        ]);
    }

    protected function loginAsStudent(int $studentId): void
    {
        session(['student_pisaysystemID' => "PS{$studentId}", 'student_grade_level' => 10]);
    }
}
