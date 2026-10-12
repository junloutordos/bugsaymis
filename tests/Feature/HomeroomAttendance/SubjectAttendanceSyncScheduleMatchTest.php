<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\SubjectAttendanceSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Only the record teacher's own live, regular, same-SY meetings may auto-add attendance dates. */
class SubjectAttendanceSyncScheduleMatchTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-08-03';

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Section $section;
    private Subject $subject;
    private User $teacher;
    private ClassRecordQuarter $quarter;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => 'Full Term', 'is_current' => true]);
        $option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = Section::create([
            'levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $this->subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Biology',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $this->teacher = User::factory()->create();
        $record = ClassRecord::create([
            'subject_id' => $this->subject->id, 'section_id' => $this->section->id,
            'grading_option_id' => $option->id, 'school_year_id' => $this->sy->id,
            'school_year' => $this->sy->name, 'subject_name' => 'Biology',
            'year_level_section' => 'G-8 '.$this->section->sectionname,
            'teacher_id' => $this->teacher->id, 'status' => 'draft',
        ]);
        $this->quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026',
        ]);
        $this->student = Student::find($id);
        ClassRecordStudent::create([
            'class_record_quarter_id' => $this->quarter->id, 'student_id' => $id,
            'family_name' => 'Doe', 'given_name' => 'Jane', 'sequence_number' => 1, 'is_active' => true,
        ]);
    }

    private function schedule(array $overrides = []): void
    {
        ClassSchedule::create(array_merge([
            'user_id' => $this->teacher->id, 'subject_id' => $this->subject->id, 'section_id' => $this->section->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'entry_type' => 'class', 'session_type' => 'regular', 'day_of_week' => 'Monday',
            'start_time' => '08:00', 'end_time' => '09:00', 'status' => 'active',
        ], $overrides));
    }

    private function sync(): int
    {
        app(SubjectAttendanceSyncService::class)->syncForStudent($this->student->id, self::MONDAY, 'present');

        return ClassRecordAttendanceDate::where('class_record_quarter_id', $this->quarter->id)->count();
    }

    public function test_own_active_regular_meeting_adds_the_date(): void
    {
        $this->schedule();
        $this->assertSame(1, $this->sync());
    }

    public function test_cancelled_row_does_not_add_a_date(): void
    {
        $this->schedule(['status' => 'cancelled']);
        $this->assertSame(0, $this->sync());
    }

    public function test_tentative_row_does_not_add_a_date(): void
    {
        $this->schedule(['status' => 'tentative']);
        $this->assertSame(0, $this->sync());
    }

    public function test_another_teachers_row_does_not_add_a_date(): void
    {
        $this->schedule(['user_id' => User::factory()->create()->id]);
        $this->assertSame(0, $this->sync());
    }

    public function test_another_school_years_row_does_not_add_a_date(): void
    {
        $other = SchoolYear::create([
            'name' => '2024-2025', 'start_date' => '2024-08-01', 'end_date' => '2025-06-30',
            'is_current' => false, 'status' => 'active',
        ]);
        $otherTerm = AcademicTerm::create(['school_year_id' => $other->id, 'name' => 'Full Term', 'is_current' => false]);
        $this->schedule(['school_year_id' => $other->id, 'academic_term_id' => $otherTerm->id]);
        $this->assertSame(0, $this->sync());
    }

    public function test_ilp_row_does_not_add_a_date(): void
    {
        $this->schedule(['session_type' => 'ilp']);
        $this->assertSame(0, $this->sync());
    }

    public function test_purge_removes_untouched_unscheduled_dates_only(): void
    {
        $this->schedule();   // Monday only
        $record = ClassRecord::first();
        $mk = function (string $day, bool $synced) {
            $d = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $this->quarter->id, 'date' => $day, 'sort_order' => 1]);
            \App\Models\ClassRecord\ClassRecordAttendanceRecord::create([
                'class_record_attendance_date_id' => $d->id,
                'class_record_student_id' => ClassRecordStudent::first()->id,
                'status' => 'present', 'synced_from_homeroom' => $synced,
            ]);

            return $d;
        };
        $monday = $mk('2026-08-03', true);
        $tuesdayAuto = $mk('2026-08-04', true);
        $tuesdayEdited = $mk('2026-08-11', false);

        $this->artisan('class-record:purge-unscheduled-attendance', ['record' => $record->id])->assertSuccessful();
        $this->assertNotNull(ClassRecordAttendanceDate::find($tuesdayAuto->id), 'dry run must not write');

        $this->artisan('class-record:purge-unscheduled-attendance', ['record' => $record->id, '--apply' => true])->assertSuccessful();

        $this->assertNotNull(ClassRecordAttendanceDate::find($monday->id));
        $this->assertNull(ClassRecordAttendanceDate::find($tuesdayAuto->id));
        $this->assertNotNull(ClassRecordAttendanceDate::find($tuesdayEdited->id));
    }
}
