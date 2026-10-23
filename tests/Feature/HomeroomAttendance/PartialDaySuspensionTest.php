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
use App\Models\SchoolCalendarEvent;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\DailyGridService;
use App\Services\HomeroomAttendance\SubjectAttendanceSyncService;
use App\Services\SchoolCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CreatesMeetingUsers;
use Tests\TestCase;

/** A suspension can cover only some hours: the classes outside the window still need attendance. */
class PartialDaySuspensionTest extends TestCase
{
    use CreatesMeetingUsers, RefreshDatabase;

    private const MONDAY = '2026-08-03';

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Section $section;
    private Subject $subject;
    private User $teacher;
    private ClassRecordQuarter $quarter;
    private ClassRecord $record;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create(['name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30', 'is_current' => true, 'status' => 'active']);
        $this->term = AcademicTerm::create(['school_year_id' => $this->sy->id, 'name' => 'Full Term', 'is_current' => true]);
        $option = GradingOption::create(['name' => 'Default', 'is_active' => true]);
        $this->section = Section::create(['levelid' => 8, 'sectionname' => 'Section-'.uniqid(), 'syid' => $this->sy->id, 'school_year_id' => $this->sy->id, 'is_active' => true]);
        $this->subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Biology',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $this->teacher = User::factory()->create();
        $this->record = ClassRecord::create([
            'subject_id' => $this->subject->id, 'section_id' => $this->section->id, 'grading_option_id' => $option->id,
            'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name, 'subject_name' => 'Biology',
            'year_level_section' => 'G-8 '.$this->section->sectionname, 'teacher_id' => $this->teacher->id, 'status' => 'draft',
        ]);
        $this->quarter = ClassRecordQuarter::create(['class_record_id' => $this->record->id, 'grading_option_id' => $option->id, 'quarter' => 1, 'is_locked' => false]);
        $id = DB::table('students')->insertGetId(['lastname' => 'Doe', 'firstname' => 'Jane', 'middlename' => '', 'sex' => 'F', 'batch' => '2026']);
        $this->student = Student::find($id);
        ClassRecordStudent::create(['class_record_quarter_id' => $this->quarter->id, 'student_id' => $id, 'family_name' => 'Doe', 'given_name' => 'Jane', 'sequence_number' => 1, 'is_active' => true]);
    }

    private function schedule(string $start, string $end): void
    {
        ClassSchedule::create([
            'user_id' => $this->teacher->id, 'subject_id' => $this->subject->id, 'section_id' => $this->section->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id, 'entry_type' => 'class',
            'session_type' => 'regular', 'day_of_week' => 'Monday', 'start_time' => $start, 'end_time' => $end, 'status' => 'active',
        ]);
    }

    private function suspend(?string $start, ?string $end, ?int $grade = null, string $type = 'suspension'): SchoolCalendarEvent
    {
        return SchoolCalendarEvent::create([
            'date' => self::MONDAY, 'event_type' => $type, 'grade_level' => $grade, 'start_time' => $start, 'end_time' => $end,
            'title' => 'Activity', 'created_by' => User::factory()->create()->id,
        ]);
    }

    private function sync(): int
    {
        app(SubjectAttendanceSyncService::class)->syncForStudent($this->student->id, self::MONDAY, 'present');

        return ClassRecordAttendanceDate::where('class_record_quarter_id', $this->quarter->id)->count();
    }

    // ── calendar service ───────────────────────────────────────────────────────

    public function test_a_partial_suspension_does_not_close_the_day_but_a_whole_day_one_does(): void
    {
        $cal = app(SchoolCalendarService::class);
        $this->suspend('08:00', '12:00');

        $this->assertTrue($cal->isSchoolDay(self::MONDAY, 8));
        $this->assertSame([], $cal->nonSchoolDays([self::MONDAY], 8));

        $this->suspend(null, null);

        $this->assertFalse($cal->isSchoolDay(self::MONDAY, 8));
        $this->assertSame([self::MONDAY], $cal->nonSchoolDays([self::MONDAY], 8));
    }

    public function test_windows_respect_grade_scope(): void
    {
        $this->suspend('08:00', '12:00', 9);
        $cal = app(SchoolCalendarService::class);

        $this->assertSame([], $cal->windowsFor([self::MONDAY], 8));
        $this->assertSame('08:00:00', $cal->windowsFor([self::MONDAY], 9)[self::MONDAY][0]['start']);
        $this->assertCount(1, $cal->windowsFor([self::MONDAY], null)[self::MONDAY] ?? $cal->windowsFor([self::MONDAY], 9)[self::MONDAY]);
    }

    public function test_overlap_rule_any_overlap_suspends_and_touching_edges_do_not(): void
    {
        $w = [['start' => '09:00:00', 'end' => '12:00:00', 'title' => 'x']];

        $this->assertTrue(SchoolCalendarService::slotSuspended('08:30', '09:30', $w));   // partial overlap suspends
        $this->assertTrue(SchoolCalendarService::slotSuspended('10:00', '11:00', $w));   // inside
        $this->assertFalse(SchoolCalendarService::slotSuspended('08:00', '09:00', $w));  // ends exactly when the window starts
        $this->assertFalse(SchoolCalendarService::slotSuspended('12:00', '13:00', $w));  // starts exactly when it ends
        $this->assertFalse(SchoolCalendarService::slotSuspended(null, null, $w));        // no times: never suspended
        $this->assertFalse(SchoolCalendarService::allSlotsSuspended([], $w));            // no slots: unknown, not suspended
        $this->assertFalse(SchoolCalendarService::allSlotsSuspended([['10:00', '11:00'], ['13:00', '14:00']], $w));
    }

    // ── class record attendance sync ───────────────────────────────────────────

    public function test_a_morning_class_inside_the_suspension_gets_no_attendance_date(): void
    {
        $this->schedule('08:00', '09:00');
        $this->suspend('07:00', '12:00');

        $this->assertSame(0, $this->sync());
    }

    public function test_an_afternoon_class_outside_the_suspension_still_gets_its_attendance_date(): void
    {
        $this->schedule('13:00', '14:00');
        $this->suspend('07:00', '12:00');

        $this->assertSame(1, $this->sync());
    }

    public function test_a_subject_with_one_class_inside_and_one_outside_the_window_still_gets_a_date(): void
    {
        $this->schedule('08:00', '09:00');
        $this->schedule('13:00', '14:00');
        $this->suspend('07:00', '12:00');

        $this->assertSame(1, $this->sync());
    }

    public function test_a_class_that_only_touches_the_window_edge_is_not_suspended(): void
    {
        $this->schedule('08:00', '09:00');
        $this->suspend('09:00', '12:00');

        $this->assertSame(1, $this->sync());
    }

    public function test_another_grades_suspension_does_not_affect_this_section(): void
    {
        $this->schedule('08:00', '09:00');
        $this->suspend('07:00', '12:00', 9);

        $this->assertSame(1, $this->sync());
    }

    public function test_a_whole_day_suspension_still_blocks_every_class(): void
    {
        $this->schedule('13:00', '14:00');
        $this->suspend(null, null);

        $this->assertSame(0, $this->sync());
    }

    // ── class record grid warning ──────────────────────────────────────────────

    public function test_the_class_record_grid_flags_only_dates_when_all_the_classes_were_suspended(): void
    {
        $this->schedule('08:00', '09:00');
        $this->suspend('07:00', '12:00');
        $affected = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $this->quarter->id, 'date' => self::MONDAY, 'sort_order' => 1]);
        $other = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $this->quarter->id, 'date' => '2026-08-10', 'sort_order' => 2]);

        $found = app(SubjectAttendanceSyncService::class)->suspensionsFor(
            $this->record->fresh(), null, [$affected->id => self::MONDAY, $other->id => '2026-08-10'],
        );

        $this->assertSame([$affected->id], array_keys($found));
        $this->assertSame('07:00:00', $found[$affected->id]['start']);
    }

    // ── homeroom daily grid ────────────────────────────────────────────────────

    public function test_homeroom_can_still_add_a_partially_suspended_day_but_not_a_whole_day_closure(): void
    {
        \App\Models\Registrar\StudentEnrollment::create([
            'student_id' => $this->student->id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01',
        ]);
        $this->suspend('08:00', '12:00');
        $grid = app(DailyGridService::class);

        $this->assertSame(self::MONDAY, $grid->addDate($this->section, $this->sy, self::MONDAY, $this->teacher->id)->date->toDateString());

        SchoolCalendarEvent::query()->delete();
        $this->suspend(null, null);
        \App\Models\HomeroomAttendance\AttendanceDate::where('section_id', $this->section->id)->delete();   // judge the 2nd attempt on the calendar alone

        $this->expectException(HttpException::class);
        $grid->addDate($this->section, $this->sy, self::MONDAY, $this->teacher->id);
    }

    // ── calendar controller ────────────────────────────────────────────────────

    private function postEvent(array $data)
    {
        return $this->actingAs($this->userWithPermissions(['academic-calendar.manage']))
            ->post(route('academic-calendar.store'), $data + ['date' => self::MONDAY, 'event_type' => 'suspension', 'title' => 'Activity']);
    }

    public function test_a_suspension_can_be_saved_with_hours(): void
    {
        $this->postEvent(['start_time' => '08:00', 'end_time' => '12:00'])->assertSessionHasNoErrors();

        $e = SchoolCalendarEvent::first();
        $this->assertSame('08:00:00', $e->start_time);
        $this->assertSame('12:00:00', $e->end_time);
    }

    public function test_hours_are_rejected_for_a_holiday_for_a_lone_time_and_for_a_backwards_window(): void
    {
        $this->postEvent(['event_type' => 'holiday', 'start_time' => '08:00', 'end_time' => '12:00'])->assertSessionHasErrors('start_time');
        $this->postEvent(['start_time' => '08:00'])->assertSessionHasErrors('end_time');
        $this->postEvent(['start_time' => '12:00', 'end_time' => '08:00'])->assertSessionHasErrors('end_time');
        $this->assertSame(0, SchoolCalendarEvent::count());
    }

    public function test_a_suspension_without_hours_is_still_a_whole_day_event(): void
    {
        $this->postEvent([])->assertSessionHasNoErrors();

        $this->assertNull(SchoolCalendarEvent::first()->start_time);
    }
}
