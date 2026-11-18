<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordAttendanceDate;
use App\Models\ClassRecord\ClassRecordAttendanceRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordStudent;
use App\Models\ClassRecord\GradingOption;
use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\HomeroomAttendance\FlagAttendanceDate;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\SchoolCalendarEvent;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\MonthlyReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Daily / Flag / Activities quarter grids: quarter bucketing off the Quarter
 * Calendar, subject-derived date columns, the RAP cross-check, write guards
 * and the landscape PDFs.
 *
 * Dates (SY 2025-2026): Q1 = Aug 1 – Oct 31 2025, Q2 = Nov 1 2025 – Jan 31 2026.
 *   Mon 2025-10-06, Tue 10-07, Wed 10-08, Sat 10-11, Mon 11-03.
 */
class AttendanceGridTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Section $section;
    private User $adviser;
    private Student $juan;
    private Student $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        $this->section = Section::create([
            'levelid' => 8, 'sectionname' => 'Emerald-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);

        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-10-31']);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2025-11-01', 'end_date' => '2026-01-31']);

        $this->adviser = $this->makeAdviser($this->section);
        $this->juan = $this->enrolled('Cruz', 'Juan', 'M');
        $this->ana = $this->enrolled('Santos', 'Ana', 'F');
    }

    // ── helpers ────────────────────────────────────────────────────────────────

    private function makeAdviser(Section $section): User
    {
        $user = User::factory()->create();

        $category = DesignationCategory::firstOrCreate(['code' => 'HR_ADV'], ['name' => 'HR_ADV', 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section->id,
            'code' => 'HRA-'.uniqid(), 'name' => 'HR Adviser', 'load_units' => 3,
            'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::create([
            'user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
        ]);
        LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section->id, 'load_units' => 3,
            'description' => 'HR Adviser', 'designation_id' => $designation->id,
        ]);

        $permission = Permission::firstOrCreate(
            ['name' => 'homeroom-attendance.log'],
            ['module' => 'Homeroom Attendance', 'description' => 'Take homeroom attendance'],
        );
        $role = Role::create(['name' => 'HomeroomAdviser_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function enrolled(string $last, string $first, string $sex): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => $last, 'firstname' => $first, 'middlename' => '', 'sex' => $sex, 'batch' => '2026',
        ]);
        StudentEnrollment::create([
            'student_id' => $id, 'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01',
        ]);

        return Student::find($id);
    }

    private function homeroomDay(string $date, array $statuses): AttendanceDate
    {
        $day = AttendanceDate::create([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => $date, 'taken_by' => $this->adviser->id,
        ]);
        foreach ($statuses as $studentId => $status) {
            AttendanceRecord::create(['homeroom_attendance_date_id' => $day->id, 'student_id' => $studentId, 'status' => $status]);
        }

        return $day;
    }

    /** A subject teacher's class-record date for this section, with one row per [student => status]. */
    private function teacherDay(string $date, array $statuses, bool $syncedFromHomeroom = false): ClassRecordAttendanceDate
    {
        $teacher = User::factory()->create();
        $subject = Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => 'Math',
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => 'lecture',
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
        $option = GradingOption::firstOrCreate(['name' => 'Default'], ['is_active' => true]);
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $this->section->id, 'grading_option_id' => $option->id,
            'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => 'G-8', 'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);
        $quarter = ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
        $cad = ClassRecordAttendanceDate::create(['class_record_quarter_id' => $quarter->id, 'date' => $date, 'sort_order' => 1]);

        foreach ($statuses as $studentId => $status) {
            $crs = ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id, 'student_id' => $studentId,
                'family_name' => 'X', 'given_name' => 'Y', 'sequence_number' => 1, 'is_active' => true,
            ]);
            ClassRecordAttendanceRecord::create([
                'class_record_attendance_date_id' => $cad->id, 'class_record_student_id' => $crs->id,
                'status' => $status, 'synced_from_homeroom' => $syncedFromHomeroom,
            ]);
        }

        return $cad;
    }

    private function grid(?int $quarter = null, ?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->adviser)->getJson(route('homeroom-attendance.daily.grid', array_filter([
            'section' => $this->section->id, 'quarter' => $quarter,
        ], fn ($v) => $v !== null)));
    }

    private function cells(array $json, int $studentId): array
    {
        return collect($json['students'])->firstWhere('student_id', $studentId)['cells'];
    }

    // ── quarter bucketing ──────────────────────────────────────────────────────

    public function test_daily_grid_buckets_saved_dates_by_quarter(): void
    {
        $this->homeroomDay('2025-10-06', [$this->juan->id => 'present', $this->ana->id => 'tardy']);
        $this->homeroomDay('2025-11-03', [$this->juan->id => 'absent', $this->ana->id => 'present']);

        $q1 = $this->grid(1)->assertOk()->json();
        $this->assertSame(['2025-10-06'], array_column($q1['columns'], 'date'));
        $this->assertSame('tardy', $this->cells($q1, $this->ana->id)['2025-10-06']['status']);

        $q2 = $this->grid(2)->assertOk()->json();
        $this->assertSame(['2025-11-03'], array_column($q2['columns'], 'date'));
        $this->assertSame('absent', $this->cells($q2, $this->juan->id)['2025-11-03']['status']);
        $this->assertTrue($q2['hasCalendar']);
    }

    public function test_dates_outside_every_quarter_go_to_unassigned(): void
    {
        SchoolYearQuarter::query()->delete();
        $this->homeroomDay('2025-10-06', [$this->juan->id => 'present', $this->ana->id => 'present']);

        $json = $this->grid()->assertOk()->json();

        $this->assertFalse($json['hasCalendar']);
        $this->assertSame(0, $json['quarter']);
        $this->assertSame(['2025-10-06'], array_column($json['columns'], 'date'));
        $this->assertContains(0, array_column($json['tabs'], 'quarter'));
    }

    // ── subject-derived columns ────────────────────────────────────────────────

    public function test_subject_teacher_dates_appear_as_unconfirmed_columns_with_suggested_status(): void
    {
        $this->teacherDay('2025-10-07', [$this->juan->id => 'absent', $this->ana->id => 'present']);

        $json = $this->grid(1)->assertOk()->json();

        $this->assertSame([['date' => '2025-10-07', 'id' => null, 'saved' => false]], $json['columns']);
        $this->assertSame('absent', $this->cells($json, $this->juan->id)['2025-10-07']['status']);
        $this->assertSame('present', $this->cells($json, $this->ana->id)['2025-10-07']['status']);
        // Unconfirmed → never counted as a school day.
        $this->assertEquals(0, collect($json['students'])->first()['totals']['days_present']);
    }

    public function test_suggestion_is_absent_only_when_absent_in_every_subject(): void
    {
        $this->teacherDay('2025-10-07', [$this->juan->id => 'absent']);
        $this->teacherDay('2025-10-07', [$this->juan->id => 'present']);

        $json = $this->grid(1)->json();

        $this->assertSame('present', $this->cells($json, $this->juan->id)['2025-10-07']['status']);
    }

    public function test_weekend_holiday_and_homeroom_synced_only_dates_are_not_derived(): void
    {
        SchoolCalendarEvent::create(['date' => '2025-10-08', 'event_type' => 'holiday', 'grade_level' => null, 'title' => 'Holiday', 'created_by' => $this->adviser->id]);
        $this->teacherDay('2025-10-11', [$this->juan->id => 'present']);                 // Saturday
        $this->teacherDay('2025-10-08', [$this->juan->id => 'present']);                 // holiday
        $this->teacherDay('2025-10-06', [$this->juan->id => 'present'], true);           // exists only because Homeroom synced into it

        $this->assertSame([], $this->grid(1)->json('columns'));
    }

    public function test_unconfirmed_column_does_not_change_the_rap_school_day_count(): void
    {
        $this->homeroomDay('2025-10-06', [$this->juan->id => 'present', $this->ana->id => 'present']);
        $this->teacherDay('2025-10-07', [$this->juan->id => 'present']);

        $report = app(MonthlyReportService::class)->generate($this->section->id, $this->sy->id, 2025, 10);

        $this->assertSame(1, (int) $report->school_days_count);
    }

    // ── writes ─────────────────────────────────────────────────────────────────

    public function test_saving_a_whole_unconfirmed_column_confirms_it(): void
    {
        $this->teacherDay('2025-10-07', [$this->juan->id => 'absent', $this->ana->id => 'present']);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.daily.records.store'), [
            'section_id' => $this->section->id,
            'records' => [
                ['date' => '2025-10-07', 'student_id' => $this->juan->id, 'status' => 'absent'],
                ['date' => '2025-10-07', 'student_id' => $this->ana->id, 'status' => 'present'],
            ],
        ])->assertOk();

        $day = AttendanceDate::where('section_id', $this->section->id)->where('date', '2025-10-07')->first();
        $this->assertNotNull($day);
        $this->assertSame(2, $day->records()->count());

        $json = $this->grid(1)->json();
        $this->assertTrue($json['columns'][0]['saved']);
    }

    public function test_add_date_creates_present_rows_and_rejects_non_school_days(): void
    {
        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.daily.dates.store'), [
            'section_id' => $this->section->id, 'date' => '2025-10-11',
        ])->assertStatus(422);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.daily.dates.store'), [
            'section_id' => $this->section->id, 'date' => '2025-10-06',
        ])->assertOk();

        $day = AttendanceDate::where('section_id', $this->section->id)->where('date', '2025-10-06')->first();
        $this->assertSame(2, $day->records()->where('status', 'present')->count());
    }

    public function test_resolved_cells_cannot_be_changed_or_deleted(): void
    {
        $day = $this->homeroomDay('2025-10-06', [$this->juan->id => 'absent', $this->ana->id => 'present']);
        $day->records()->where('student_id', $this->juan->id)->update(['excused_status' => 'excused']);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.daily.records.store'), [
            'section_id' => $this->section->id,
            'records' => [['date' => '2025-10-06', 'student_id' => $this->juan->id, 'status' => 'present']],
        ])->assertStatus(422);

        $this->actingAs($this->adviser)->deleteJson(route('homeroom-attendance.daily.dates.destroy', $day->id))
            ->assertStatus(422);

        $this->assertSame('absent', $day->records()->where('student_id', $this->juan->id)->value('status'));
    }

    public function test_unresolved_date_can_be_deleted(): void
    {
        $day = $this->homeroomDay('2025-10-06', [$this->juan->id => 'present']);

        $this->actingAs($this->adviser)->deleteJson(route('homeroom-attendance.daily.dates.destroy', $day->id))->assertOk();

        $this->assertNull(AttendanceDate::find($day->id));
    }

    public function test_an_adviser_cannot_open_or_write_another_sections_grid(): void
    {
        $other = Section::create([
            'levelid' => 8, 'sectionname' => 'Other-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $stranger = $this->makeAdviser($other);

        $this->grid(1, $stranger)->assertForbidden();
        $this->actingAs($stranger)->postJson(route('homeroom-attendance.daily.dates.store'), [
            'section_id' => $this->section->id, 'date' => '2025-10-06',
        ])->assertForbidden();

        $day = $this->homeroomDay('2025-10-06', [$this->juan->id => 'present']);
        $this->actingAs($stranger)->deleteJson(route('homeroom-attendance.daily.dates.destroy', $day->id))->assertForbidden();
    }

    public function test_saving_a_student_not_on_the_roster_is_rejected(): void
    {
        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.daily.records.store'), [
            'section_id' => $this->section->id,
            'records' => [['date' => '2025-10-06', 'student_id' => 999999, 'status' => 'present']],
        ])->assertStatus(422);
    }

    // ── RAP cross-check ────────────────────────────────────────────────────────

    public function test_rap_check_flags_a_report_that_is_stale_after_an_edit(): void
    {
        $day = $this->homeroomDay('2025-10-06', [$this->juan->id => 'present', $this->ana->id => 'present']);

        $report = app(MonthlyReportService::class)->generate($this->section->id, $this->sy->id, 2025, 10);

        $fresh = $this->grid(1)->json('rapChecks.0');
        $this->assertSame($report->id, $fresh['report_id']);
        $this->assertFalse($fresh['stale']);

        $day->records()->where('student_id', $this->juan->id)->update(['status' => 'tardy']);

        $stale = $this->grid(1)->json('rapChecks.0');
        $this->assertTrue($stale['stale']);
        $this->assertArrayHasKey((string) $this->juan->id, $stale['mismatches']);
        $this->assertArrayNotHasKey((string) $this->ana->id, $stale['mismatches']);
    }

    public function test_rap_check_reports_months_without_a_report(): void
    {
        $this->homeroomDay('2025-10-06', [$this->juan->id => 'present', $this->ana->id => 'present']);

        $check = $this->grid(1)->json('rapChecks.0');

        $this->assertNull($check['report_id']);
        $this->assertFalse($check['stale']);
        $this->assertSame(1, $check['school_days_grid']);
    }

    public function test_tally_matches_the_cim_formula_used_by_the_stored_report(): void
    {
        $this->homeroomDay('2025-10-06', [$this->juan->id => 'tardy', $this->ana->id => 'present']);
        $this->homeroomDay('2025-10-07', [$this->juan->id => 'absent', $this->ana->id => 'present']);

        $json = $this->grid(1)->json();
        $juan = collect($json['students'])->firstWhere('student_id', $this->juan->id)['totals'];
        $report = app(MonthlyReportService::class)->generate($this->section->id, $this->sy->id, 2025, 10);
        $line = $report->lines->firstWhere('student_id', $this->juan->id);

        // 2 school days − (1 tardy × 0.2 + 1 unexcused absence × 1.0) = 0.8
        $this->assertEquals(0.8, $juan['days_present']);
        $this->assertEquals($line->days_present, $juan['days_present']);
    }

    // ── Flag ───────────────────────────────────────────────────────────────────

    public function test_flag_dates_are_added_manually_and_saved_per_event_type(): void
    {
        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.flag.dates.store'), [
            'section_id' => $this->section->id, 'event_type' => 'flag_ceremony', 'date' => '2025-10-06',
        ])->assertOk();

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.flag.records.store'), [
            'section_id' => $this->section->id, 'event_type' => 'flag_ceremony',
            'records' => [['date' => '2025-10-06', 'student_id' => $this->juan->id, 'status' => 'tardy']],
        ])->assertOk();

        $ceremony = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.flag.grid', [
            'section' => $this->section->id, 'event_type' => 'flag_ceremony', 'quarter' => 1,
        ]))->assertOk()->json();
        $this->assertSame('tardy', $ceremony['students'][0]['cells']['2025-10-06']['status']);
        $this->assertSame(1, $ceremony['students'][0]['totals']['tardy']);

        $retreat = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.flag.grid', [
            'section' => $this->section->id, 'event_type' => 'flag_retreat', 'quarter' => 1,
        ]))->json();
        $this->assertSame([], $retreat['columns']);
    }

    public function test_flag_save_for_a_date_that_was_never_added_is_rejected_and_nothing_derives_from_subjects(): void
    {
        $this->teacherDay('2025-10-07', [$this->juan->id => 'present']);

        $grid = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.flag.grid', [
            'section' => $this->section->id, 'event_type' => 'flag_ceremony', 'quarter' => 1,
        ]))->json();
        $this->assertSame([], $grid['columns']);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.flag.records.store'), [
            'section_id' => $this->section->id, 'event_type' => 'flag_ceremony',
            'records' => [['date' => '2025-10-07', 'student_id' => $this->juan->id, 'status' => 'absent']],
        ])->assertStatus(422);

        $this->assertSame(0, FlagAttendanceDate::count());
    }

    public function test_flag_date_can_be_deleted_and_is_scope_checked(): void
    {
        $date = FlagAttendanceDate::create([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'event_type' => 'flag_retreat', 'date' => '2025-10-06', 'taken_by' => $this->adviser->id,
        ]);
        FlagAttendanceRecord::create(['homeroom_flag_attendance_date_id' => $date->id, 'student_id' => $this->juan->id, 'status' => 'present']);

        $other = Section::create([
            'levelid' => 8, 'sectionname' => 'Other-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $this->actingAs($this->makeAdviser($other))
            ->deleteJson(route('homeroom-attendance.flag.dates.destroy', $date->id))->assertForbidden();

        $this->actingAs($this->adviser)
            ->deleteJson(route('homeroom-attendance.flag.dates.destroy', $date->id))->assertOk();
        $this->assertNull(FlagAttendanceDate::find($date->id));
    }

    // ── Activities ─────────────────────────────────────────────────────────────

    public function test_activities_grid_lists_the_quarters_activities_with_am_pm(): void
    {
        $q1 = ActivityLog::create([
            'section_id' => $this->section->id, 'title' => 'Intramurals', 'activity_date' => '2025-10-06',
            'is_off_campus' => false, 'created_by' => $this->adviser->id,
        ]);
        ActivityRecord::create(['homeroom_activity_log_id' => $q1->id, 'student_id' => $this->juan->id, 'am_status' => 'present', 'pm_status' => 'absent']);
        ActivityLog::create([
            'section_id' => $this->section->id, 'title' => 'Field Trip', 'activity_date' => '2025-11-03',
            'is_off_campus' => true, 'created_by' => $this->adviser->id,
        ]);

        $json = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.activities.grid', [
            'section' => $this->section->id, 'quarter' => 1,
        ]))->assertOk()->json();

        $this->assertSame(['Intramurals'], array_column($json['activities'], 'title'));
        $juan = collect($json['students'])->firstWhere('student_id', $this->juan->id);
        $this->assertSame(['am' => 'present', 'pm' => 'absent', 'remarks' => null, 'excused' => 'n_a'], $juan['cells'][$q1->id]);
        $this->assertSame(['attended' => 1, 'missed' => 1], $juan['totals']);
        $ana = collect($json['students'])->firstWhere('student_id', $this->ana->id);
        $this->assertNull($ana['cells'][$q1->id]);
    }

    // ── PDFs ───────────────────────────────────────────────────────────────────

    public function test_each_quarter_pdf_renders(): void
    {
        $this->homeroomDay('2025-10-06', [$this->juan->id => 'absent', $this->ana->id => 'present']);
        $log = ActivityLog::create([
            'section_id' => $this->section->id, 'title' => 'Intramurals', 'activity_date' => '2025-10-06',
            'is_off_campus' => false, 'created_by' => $this->adviser->id,
        ]);
        ActivityRecord::create(['homeroom_activity_log_id' => $log->id, 'student_id' => $this->juan->id, 'am_status' => 'present', 'pm_status' => 'present']);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.flag.dates.store'), [
            'section_id' => $this->section->id, 'event_type' => 'flag_retreat', 'date' => '2025-10-06',
        ])->assertOk();

        foreach ([
            route('homeroom-attendance.daily.print', ['section' => $this->section->id, 'quarter' => 1]),
            route('homeroom-attendance.activities.print', ['section' => $this->section->id, 'quarter' => 1]),
            route('homeroom-attendance.flag.print-quarter', ['section' => $this->section->id, 'event_type' => 'flag_retreat', 'quarter' => 1]),
        ] as $url) {
            $response = $this->actingAs($this->adviser)->get($url)->assertOk();
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        }
    }

    public function test_pdf_is_scope_checked(): void
    {
        $other = Section::create([
            'levelid' => 8, 'sectionname' => 'Other-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);

        $this->actingAs($this->makeAdviser($other))
            ->get(route('homeroom-attendance.daily.print', ['section' => $this->section->id, 'quarter' => 1]))
            ->assertForbidden();
    }
}
