<?php

namespace Tests\Feature\HomeroomAttendance\Concerns;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait BuildsHomeroomFixtures
{
    protected SchoolYear $sy;

    protected AcademicTerm $term;

    protected GradingOption $option;

    protected Section $section;

    protected function setUpHomeroom(): void
    {
        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = $this->makeSection('Section-'.uniqid());
    }

    protected function makeSection(string $name): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => $name, 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    protected function makeStudent(): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);

        return Student::find($id);
    }

    protected function enrollInHomeroom(Student $student): void
    {
        StudentEnrollment::firstOrCreate(
            ['student_id' => $student->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id],
            ['status' => 'enrolled', 'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-08-01'],
        );
    }

    protected function makeHomeroomRecord(Student $student, string $date, string $status): AttendanceRecord
    {
        $taker = User::factory()->create();
        $attendanceDate = AttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'date' => $date],
            ['school_year_id' => $this->sy->id, 'taken_by' => $taker->id],
        );

        return AttendanceRecord::create([
            'homeroom_attendance_date_id' => $attendanceDate->id, 'student_id' => $student->id, 'status' => $status,
        ]);
    }

    /** Subject-level row. $classSection defaults to the homeroom; pass another Section to model Science Core/Elective synthetic sections. */
    protected function makeCutClass(Student $student, string $date, string $status = 'cut_class', ?Section $classSection = null, ?User $teacher = null): ClassRecordAttendanceRecord
    {
        $classSection ??= $this->section;
        $teacher ??= User::factory()->create();
        $subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Subject '.uniqid(),
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $classSection->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$classSection->levelid} {$classSection->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $crStudent = ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => $student->lastname, 'given_name' => $student->firstname,
            'sequence_number' => 1, 'is_active' => true,
        ]);
        $attDate = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => $date, 'sort_order' => 1]);

        return ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $attDate->id, 'class_record_student_id' => $crStudent->id,
            'status' => $status, 'excused_status' => 'n_a',
        ]);
    }

    protected function makeRegistrar(): User
    {
        $user = User::factory()->create();
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.admission-slip.issue'],
            ['module' => 'HomeroomAttendance', 'description' => 'Issue Class Admission Slips'],
        );
        $role = \App\Models\Role::create(['name' => 'Registrar_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user;
    }
}
