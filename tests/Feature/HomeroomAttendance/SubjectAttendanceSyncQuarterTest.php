<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\DailyAttendanceService;
use App\Services\HomeroomAttendance\SubjectAttendanceSyncService;
use App\Models\ClassRecord\SchoolYearQuarter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A Homeroom day must land only in the quarter it belongs to. */
class SubjectAttendanceSyncQuarterTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private GradingOption $option;
    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => 'Full Term', 'is_current' => true,
        ]);
        $this->option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function makeSubject(string $name = 'Subject 1'): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function makeClassRecord(User $teacher, Subject $subject): ClassRecord
    {
        return ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $this->section->id,
            'grading_option_id' => $this->option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => "G-{$this->section->levelid} {$this->section->sectionname}",
            'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
    }

    private function makeStudent(): Student
    {
        // Student is deliberately read-only ($guarded = ['*']) — tests insert
        // directly the same way real enrollment data already exists.
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);

        return Student::find($id);
    }

    private function enroll(Student $student, ClassRecordQuarter $quarter): ClassRecordStudent
    {
        StudentEnrollment::create([
            'student_id' => $student->id, 'section_id' => $this->section->id,
            'school_year_id' => $this->sy->id, 'status' => 'enrolled',
            'grade_level' => $this->section->levelid, 'enrollment_date' => '2025-08-01',
        ]);

        return ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => $student->lastname, 'given_name' => $student->firstname,
            'sequence_number' => 1, 'is_active' => true,
        ]);
    }

    private function makeClassSchedule(User $teacher, Subject $subject, string $day): ClassSchedule
    {
        return ClassSchedule::create([
            'user_id' => $teacher->id, 'subject_id' => $subject->id, 'section_id' => $this->section->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'entry_type' => 'class', 'session_type' => 'regular', 'day_of_week' => $day,
            'start_time' => '08:00', 'end_time' => '09:00', 'status' => 'active',
        ]);
    }

    private function setUpRecordWithTwoQuarters(): array
    {
        $teacher = User::factory()->create();
        $subject = $this->makeSubject();
        $record = $this->makeClassRecord($teacher, $subject);
        $student = $this->makeStudent();
        $quarters = [];
        foreach ([1, 2] as $n) {
            $quarters[$n] = ClassRecordQuarter::create([
                'class_record_id' => $record->id, 'grading_option_id' => $this->option->id, 'quarter' => $n, 'is_locked' => false,
            ]);
            $n === 1
                ? $this->enroll($student, $quarters[$n])
                : ClassRecordStudent::create([
                    'class_record_quarter_id' => $quarters[$n]->id, 'student_id' => $student->id,
                    'family_name' => $student->lastname, 'given_name' => $student->firstname,
                    'sequence_number' => 1, 'is_active' => true,
                ]);
        }
        $this->makeClassSchedule($teacher, $subject, 'Monday');

        return [$student, $quarters];
    }

    private function datesIn(ClassRecordQuarter $quarter): int
    {
        return ClassRecordAttendanceDate::where('class_record_quarter_id', $quarter->id)->count();
    }

    public function test_homeroom_day_syncs_only_into_the_quarter_it_falls_in(): void
    {
        [$student, $q] = $this->setUpRecordWithTwoQuarters();
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2026-06-01', 'end_date' => '2026-08-14']);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-08-17', 'end_date' => '2026-10-30']);

        app(SubjectAttendanceSyncService::class)->syncForStudent($student->id, '2026-08-03', 'present');

        $this->assertSame(1, $this->datesIn($q[1]));
        $this->assertSame(0, $this->datesIn($q[2]), 'Q1 attendance leaked into Q2.');

        app(SubjectAttendanceSyncService::class)->syncForStudent($student->id, '2026-08-24', 'present');

        $this->assertSame(1, $this->datesIn($q[1]));
        $this->assertSame(1, $this->datesIn($q[2]));
    }

    public function test_without_a_quarter_calendar_only_the_lowest_open_quarter_receives_the_day(): void
    {
        [$student, $q] = $this->setUpRecordWithTwoQuarters();

        app(SubjectAttendanceSyncService::class)->syncForStudent($student->id, '2026-08-03', 'present');

        $this->assertSame(1, $this->datesIn($q[1]));
        $this->assertSame(0, $this->datesIn($q[2]));
    }

    public function test_purge_command_deletes_forward_leaks_and_moves_stranded_rows(): void
    {
        [$student, $q] = $this->setUpRecordWithTwoQuarters();
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2026-06-01', 'end_date' => '2026-08-14']);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-08-17', 'end_date' => '2026-10-30']);
        $crs = fn ($n) => ClassRecordStudent::where('class_record_quarter_id', $q[$n]->id)->first();

        $mk = function (int $n, string $day) use ($q, $crs) {
            $d = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $q[$n]->id, 'date' => $day, 'sort_order' => 1]);
            ClassRecordAttendanceRecord::create([
                'class_record_attendance_date_id' => $d->id, 'class_record_student_id' => $crs($n)->id,
                'status' => 'absent', 'synced_from_homeroom' => true,
            ]);

            return $d;
        };

        $leaked = $mk(2, '2026-08-03');     // Q1 day leaked into Q2
        $stranded = $mk(1, '2026-08-24');   // Q2 day stuck in Q1
        $edited = $mk(2, '2026-08-04');     // Q1 day in Q2, but teacher-edited
        ClassRecordAttendanceRecord::where('class_record_attendance_date_id', $edited->id)->update(['synced_from_homeroom' => false]);

        $this->artisan('class-record:purge-misplaced-attendance')->assertSuccessful();
        $this->assertNotNull(ClassRecordAttendanceDate::find($leaked->id), 'dry run must not write');

        $this->artisan('class-record:purge-misplaced-attendance', ['--apply' => true])->assertSuccessful();

        $this->assertNull(ClassRecordAttendanceDate::find($leaked->id));
        $this->assertNull(ClassRecordAttendanceDate::find($stranded->id));
        $this->assertNotNull(ClassRecordAttendanceDate::find($edited->id), 'teacher-edited cell must be kept');
        $moved = ClassRecordAttendanceDate::where('class_record_quarter_id', $q[2]->id)->where('date', '2026-08-24')->first();
        $this->assertNotNull($moved);
        $this->assertSame('absent', $moved->records()->first()->status);
    }
}
