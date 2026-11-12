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
use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyLoad;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\FacultyLoading\Subject;
use App\Mail\SubjectAttendanceReminderMail;
use App\Models\HomeroomAttendance\AttendanceReminder;
use App\Models\HomeroomAttendance\AttendanceSetting;
use App\Models\HomeroomAttendance\ComplianceWaiver;
use App\Services\HomeroomAttendance\ComplianceReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use App\Models\Permission;
use App\Models\Registrar\StudentEnrollment;
use App\Models\Role;
use App\Models\SchoolCalendarEvent;
use App\Models\Student;
use App\Models\User;
use App\Notifications\RequestStatusNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Subject-teacher attendance compliance: expected (weekly schedule) vs logged
 * (teacher-originated Class Record rows), the grid strip, the coordinator
 * overview and the reminders.
 *
 * "Today" is frozen to Wed 2025-10-08. Math meets Mon + Wed.
 *   Mon 2025-10-06 / Wed 2025-10-08 are the interesting days; Q1 = Aug 1 – Oct 31.
 */
class SubjectComplianceTest extends TestCase
{
    use RefreshDatabase;

    private SchoolYear $sy;
    private AcademicTerm $term;
    private Section $section;
    private User $adviser;
    private User $mathTeacher;
    private Subject $math;
    private ClassRecordQuarter $mathQuarter;
    private Student $juan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2025-10-08 10:00:00');

        $this->sy = SchoolYear::create([
            'name' => '2025-2026', 'start_date' => '2025-08-01', 'end_date' => '2026-06-30',
            'is_current' => true, 'status' => 'active',
        ]);
        $this->term = AcademicTerm::create([
            'school_year_id' => $this->sy->id, 'name' => '1st Semester', 'term_type' => '1st_semester',
            'start_date' => '2025-08-01', 'end_date' => '2025-12-31', 'is_current' => true,
        ]);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 1, 'start_date' => '2025-08-01', 'end_date' => '2025-10-31']);

        $this->section = $this->makeSection();
        $this->adviser = $this->makeAdviser($this->section);
        $this->juan = $this->enroll($this->section);

        $this->mathTeacher = User::factory()->create(['name' => 'Ms. Math']);
        $this->math = $this->makeSubject('Math');
        $this->schedule($this->section, $this->math, $this->mathTeacher, ['Monday', 'Wednesday']);
        $this->mathQuarter = $this->classRecordQuarter($this->section, $this->math, $this->mathTeacher);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ────────────────────────────────────────────────────────────────

    private function makeSection(): Section
    {
        return Section::create([
            'levelid' => 8, 'sectionname' => 'Sec-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
    }

    private function grant(User $user, string $permissionName): void
    {
        $permission = Permission::firstOrCreate(['name' => $permissionName], ['module' => 'Homeroom Attendance', 'description' => $permissionName]);
        $role = Role::create(['name' => 'Role_'.uniqid()]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
    }

    private function designate(User $user, ?Section $section, string $categoryCode, string $code): void
    {
        $category = DesignationCategory::firstOrCreate(['code' => $categoryCode], ['name' => $categoryCode, 'is_active' => true]);
        $designation = Designation::create([
            'designation_category_id' => $category->id, 'section_id' => $section?->id,
            'code' => $code, 'name' => 'Homeroom', 'load_units' => 3, 'assignment_type' => 'admin', 'is_active' => true,
        ]);
        $facultyLoad = FacultyLoad::firstOrCreate(
            ['user_id' => $user->id, 'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id],
        );
        LoadAssignment::create([
            'faculty_load_id' => $facultyLoad->id, 'user_id' => $user->id,
            'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
            'assignment_type' => 'admin', 'section_id' => $section?->id, 'load_units' => 3,
            'description' => 'Homeroom', 'designation_id' => $designation->id,
        ]);
    }

    private function makeAdviser(Section $section): User
    {
        $user = User::factory()->create();
        $this->designate($user, $section, 'HR_ADV', 'HRA-'.uniqid());
        $this->grant($user, 'homeroom-attendance.log');

        return $user;
    }

    private function enroll(Section $section): Student
    {
        $id = DB::table('students')->insertGetId([
            'lastname' => 'Cruz', 'firstname' => 'Juan '.uniqid(), 'middlename' => '', 'sex' => 'M', 'batch' => '2026',
        ]);
        StudentEnrollment::create([
            'student_id' => $id, 'section_id' => $section->id, 'school_year_id' => $this->sy->id,
            'status' => 'enrolled', 'grade_level' => 8, 'enrollment_date' => '2025-08-01',
        ]);

        return Student::find($id);
    }

    private function makeSubject(string $name, string $type = 'lecture'): Subject
    {
        return Subject::create([
            'school_year_id' => $this->sy->id, 'code' => 'SUBJ-'.uniqid(), 'name' => $name,
            'credit_units' => 3, 'lecture_hours' => 3, 'load_units' => 3, 'subject_type' => $type,
            'grade_level' => 8, 'sessions_per_week' => 5, 'minutes_per_session' => 60, 'is_active' => true,
        ]);
    }

    private function schedule(Section $section, Subject $subject, User $teacher, array $days, array $override = []): void
    {
        foreach ($days as $day) {
            ClassSchedule::create(array_merge([
                'user_id' => $teacher->id, 'subject_id' => $subject->id, 'section_id' => $section->id,
                'school_year_id' => $this->sy->id, 'academic_term_id' => $this->term->id,
                'entry_type' => 'class', 'session_type' => 'regular', 'day_of_week' => $day,
                'start_time' => '08:00', 'end_time' => '09:00', 'status' => 'active',
            ], $override));
        }
    }

    private function classRecordQuarter(Section $section, Subject $subject, User $teacher): ClassRecordQuarter
    {
        $option = GradingOption::firstOrCreate(['name' => 'Default'], ['is_active' => true]);
        $record = ClassRecord::create([
            'subject_id' => $subject->id, 'section_id' => $section->id, 'grading_option_id' => $option->id,
            'school_year_id' => $this->sy->id, 'school_year' => $this->sy->name, 'subject_name' => $subject->name,
            'year_level_section' => 'G-8', 'teacher_id' => $teacher->id, 'status' => 'draft',
        ]);

        return ClassRecordQuarter::create([
            'class_record_id' => $record->id, 'grading_option_id' => $option->id, 'quarter' => 1, 'is_locked' => false,
        ]);
    }

    /** Teacher logs a date for a student row; $synced = true simulates Homeroom's own pre-fill. */
    private function log(ClassRecordQuarter $quarter, string $date, Student $student, bool $synced = false): void
    {
        $cad = ClassRecordAttendanceDate::firstOrCreate(
            ['class_record_quarter_id' => $quarter->id, 'date' => $date], ['sort_order' => 1],
        );
        $crs = ClassRecordStudent::firstOrCreate(
            ['class_record_quarter_id' => $quarter->id, 'student_id' => $student->id],
            ['family_name' => 'X', 'given_name' => 'Y', 'sequence_number' => 1, 'is_active' => true],
        );
        ClassRecordAttendanceRecord::create([
            'class_record_attendance_date_id' => $cad->id, 'class_record_student_id' => $crs->id,
            'status' => 'present', 'synced_from_homeroom' => $synced,
        ]);
    }

    private function matrix(?Section $section = null, ?User $as = null, int $quarter = 1): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->adviser)->getJson(route('homeroom-attendance.compliance.matrix', [
            'section' => ($section ?? $this->section)->id, 'quarter' => $quarter,
        ]));
    }

    private function cellState(array $json, string $date): ?string
    {
        return $json['cells'][$this->math->id.'_'.$this->mathTeacher->id][$date] ?? null;
    }

    // ── matrix ─────────────────────────────────────────────────────────────────

    public function test_logged_missing_pending_and_unscheduled_days(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);

        $json = $this->matrix()->assertOk()->json();

        $this->assertSame('logged', $this->cellState($json, '2025-10-06'));    // Mon, teacher logged
        $this->assertSame('missing', $this->cellState($json, '2025-10-01'));   // Wed, nobody logged
        $this->assertSame('pending', $this->cellState($json, '2025-10-08'));   // today
        $this->assertNull($this->cellState($json, '2025-10-07'));              // Tue — Math doesn't meet
        $this->assertNotContains('2025-10-09', $json['dates']);                // future
    }

    public function test_rows_prefilled_by_the_adviser_do_not_count_as_logged(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan, true);

        $json = $this->matrix()->json();

        $this->assertSame('missing', $this->cellState($json, '2025-10-06'));
    }

    public function test_a_teacher_editing_a_prefilled_cell_counts_as_logged(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan, true);
        ClassRecordAttendanceRecord::query()->update(['synced_from_homeroom' => false, 'status' => 'absent']);

        $this->assertSame('logged', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    // ── covering teacher (ERR-2026-0196) ───────────────────────────────────────

    private function approvedTravel(User $traveler, string $from, string $to, string $status = 'ocd_approved'): void
    {
        DB::table('travel_requests')->insert([
            'traveler_id' => $traveler->id, 'created_by' => $traveler->id, 'destination' => 'Manila', 'purpose' => 'Seminar',
            'start_date' => $from, 'end_date' => $to, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A different teacher logs attendance for the same section on a different subject's record. */
    private function coverLog(string $date): User
    {
        $cover = User::factory()->create(['name' => 'Ms. Cover']);
        $cs = $this->makeSubject('Computer Science');
        $this->log($this->classRecordQuarter($this->section, $cs, $cover), $date, $this->juan);

        return $cover;
    }

    public function test_a_slot_is_covered_when_the_teacher_is_on_approved_travel_and_someone_else_logged_the_section(): void
    {
        $this->approvedTravel($this->mathTeacher, '2025-10-06', '2025-10-06');
        $this->coverLog('2025-10-06');

        $json = $this->matrix()->json();

        $this->assertSame('logged', $this->cellState($json, '2025-10-06'));
        $this->assertSame('Ms. Cover', $json['covered'][$this->math->id.'_'.$this->mathTeacher->id]['2025-10-06']);
        $this->assertSame(1, $json['summary']['logged']);   // the covered Monday; every other Math day is still missing
    }

    public function test_approved_leave_also_makes_a_slot_coverable(): void
    {
        DB::table('leave_applications')->insert([
            'control_no' => 'LV-T', 'user_id' => $this->mathTeacher->id, 'leave_type_id' => DB::table('leave_types')->insertGetId(['name' => 'Test', 'code' => 'T']),
            'date_from' => '2025-10-06', 'date_to' => '2025-10-06', 'days_applied' => 1, 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->coverLog('2025-10-06');

        $this->assertSame('logged', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    public function test_no_travel_means_another_teachers_log_does_not_cover_the_slot(): void
    {
        $this->coverLog('2025-10-06');

        $this->assertSame('missing', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    public function test_travel_without_any_cover_log_stays_missing(): void
    {
        $this->approvedTravel($this->mathTeacher, '2025-10-06', '2025-10-06');

        $this->assertSame('missing', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    public function test_unapproved_or_cancelled_travel_does_not_count(): void
    {
        $this->approvedTravel($this->mathTeacher, '2025-10-06', '2025-10-06', 'submitted');
        $this->approvedTravel($this->mathTeacher, '2025-10-06', '2025-10-06', 'cancelled');
        $this->coverLog('2025-10-06');

        $this->assertSame('missing', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    public function test_a_teacher_prefilled_row_from_homeroom_is_not_a_cover(): void
    {
        $this->approvedTravel($this->mathTeacher, '2025-10-06', '2025-10-06');
        $cover = User::factory()->create();
        $cs = $this->makeSubject('Computer Science');
        $this->log($this->classRecordQuarter($this->section, $cs, $cover), '2025-10-06', $this->juan, true);

        $this->assertSame('missing', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    public function test_days_nobody_logged_are_listed_even_though_they_have_no_grid_column(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);

        $json = $this->matrix()->json();

        $this->assertContains('2025-10-01', $json['noneLoggedDays']);
        $this->assertNotContains('2025-10-06', $json['noneLoggedDays']);
        $this->assertNotContains('2025-10-08', $json['noneLoggedDays']); // today is still pending
    }

    public function test_a_time_bounded_suspension_excuses_only_the_classes_inside_its_window(): void
    {
        // Math meets 08:00–09:00. Wed 10-01: morning suspension covers it. Mon 10-06: afternoon-only suspension does not.
        SchoolCalendarEvent::create(['date' => '2025-10-01', 'event_type' => 'suspension', 'grade_level' => null, 'start_time' => '07:00', 'end_time' => '12:00', 'title' => 'Morning activity', 'created_by' => $this->adviser->id]);
        SchoolCalendarEvent::create(['date' => '2025-10-06', 'event_type' => 'suspension', 'grade_level' => null, 'start_time' => '13:00', 'end_time' => '16:00', 'title' => 'Afternoon activity', 'created_by' => $this->adviser->id]);

        $json = $this->matrix()->json();

        $this->assertContains('2025-10-01', $json['dates']);                 // the day is still a school day
        $this->assertNull($this->cellState($json, '2025-10-01'));            // but the suspended class is not expected
        $this->assertSame('missing', $this->cellState($json, '2025-10-06')); // the unaffected class still needs attendance
    }

    public function test_holidays_and_non_active_schedules_are_not_expected(): void
    {
        SchoolCalendarEvent::create(['date' => '2025-10-01', 'event_type' => 'holiday', 'grade_level' => null, 'title' => 'Holiday', 'created_by' => $this->adviser->id]);
        $tentativeTeacher = User::factory()->create(['name' => 'Tentative T']);
        $this->schedule($this->section, $this->makeSubject('Art'), $tentativeTeacher, ['Monday'], ['status' => 'tentative']);
        $this->schedule($this->section, $this->makeSubject('ILP'), $tentativeTeacher, ['Monday'], ['session_type' => 'ilp']);

        $json = $this->matrix()->json();

        $this->assertNotContains('2025-10-01', $json['dates']);
        $this->assertSame(['Math'], array_column($json['subjects'], 'subject_name'));
    }

    public function test_per_subject_and_summary_totals(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);

        $json = $this->matrix()->json();
        $row = $json['subjects'][0];

        $this->assertSame(1, $row['logged']);
        $this->assertSame(1, $row['pending']);
        $this->assertGreaterThan(1, $row['missing']);
        $this->assertSame($row['logged'], $json['summary']['logged']);
        $this->assertSame((int) round(1 / (1 + $row['missing']) * 100), $row['rate']);
    }

    public function test_daily_grid_payload_carries_the_per_date_strip(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);

        $grid = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.daily.grid', [
            'section' => $this->section->id, 'quarter' => 1,
        ]))->assertOk()->json('compliance');

        $this->assertSame(1, $grid['byDate']['2025-10-06']['logged']);
        $this->assertSame(1, $grid['byDate']['2025-10-06']['expected']);
        $this->assertSame([], $grid['byDate']['2025-10-06']['missing']);
        $this->assertSame('Math', $grid['byDate']['2025-10-01']['missing'][0]['subject']);
        $this->assertContains('2025-10-01', $grid['noneLoggedDays']);
    }

    public function test_by_date_lists_each_subjects_state_for_the_day_panel(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);

        $grid = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.daily.grid', [
            'section' => $this->section->id, 'quarter' => 1,
        ]))->assertOk()->json('compliance');

        $logged = $grid['byDate']['2025-10-06']['subjects'][0];
        $this->assertSame(['Math', 'logged', $this->mathTeacher->id], [$logged['subject'], $logged['state'], $logged['teacher_id']]);
        $this->assertSame('missing', $grid['byDate']['2025-10-01']['subjects'][0]['state']);
    }

    public function test_excused_meeting_appears_in_the_day_panel_without_changing_the_count(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);
        $this->waive($this->adviser, ['2025-10-01'], $this->math->id)->assertOk();

        $byDate = app(\App\Services\HomeroomAttendance\SubjectComplianceService::class)
            ->matrix($this->section, $this->sy, 1)['byDate'];

        // 10-01 is fully excused, so the strip shows no entry for it at all.
        $this->assertArrayNotHasKey('2025-10-01', $byDate);
        $this->assertSame(1, $byDate['2025-10-06']['expected']);
    }

    public function test_monitor_deep_link_only_honours_sections_the_user_may_access(): void
    {
        $other = $this->makeSection();

        $mine = $this->actingAs($this->adviser)->get(route('homeroom-attendance.monitor', [
            'section' => $this->section->id, 'quarter' => 1, 'teacher' => $this->mathTeacher->id,
        ]))->assertOk();
        $mine->assertInertia(fn ($page) => $page->where('initialSection', $this->section->id)->where('initialQuarter', 1)->where('initialTeacher', $this->mathTeacher->id));

        $this->actingAs($this->adviser)->get(route('homeroom-attendance.monitor', ['section' => $other->id, 'quarter' => 9]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('initialSection', null)->where('initialQuarter', null));
    }

    public function test_an_adviser_cannot_read_another_sections_matrix(): void
    {
        $other = $this->makeSection();
        $stranger = $this->makeAdviser($other);

        $this->matrix($this->section, $stranger)->assertForbidden();
        $this->matrix($other, $stranger)->assertOk();
    }

    // ── overview (coordinator / admin) ─────────────────────────────────────────

    private function coordinator(): User
    {
        $user = User::factory()->create();
        $this->designate($user, null, 'COORD', 'COORD-HRG8');
        $this->grant($user, 'homeroom-attendance.coordinator-review');
        $this->grant($user, 'homeroom-attendance.log');

        return $user;
    }

    public function test_overview_is_coordinator_only(): void
    {
        $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.compliance.overview'))->assertForbidden();
        $this->actingAs($this->adviser)->get(route('homeroom-attendance.compliance.index'))->assertForbidden();
    }

    public function test_coordinator_overview_ranks_sections_and_teachers(): void
    {
        $this->log($this->mathQuarter, '2025-10-06', $this->juan);

        $second = $this->makeSection();
        $this->enroll($second);
        $sciTeacher = User::factory()->create(['name' => 'Mr. Sci']);
        $sci = $this->makeSubject('Science');
        $this->schedule($second, $sci, $sciTeacher, ['Monday', 'Wednesday']);

        $json = $this->actingAs($this->coordinator())->getJson(route('homeroom-attendance.compliance.overview', ['quarter' => 1]))
            ->assertOk()->json();

        $this->assertCount(2, $json['sections']);
        // The section where nobody logged anything ranks first (most missing).
        $this->assertSame($second->id, $json['sections'][0]['section_id']);
        $this->assertGreaterThan($json['sections'][1]['missing'], $json['sections'][0]['missing']);

        $this->assertSame('Mr. Sci', $json['teachers'][0]['teacher_name']);
        $this->assertSame(0, $json['teachers'][0]['rate']);
        $this->assertContains('Ms. Math', array_column($json['teachers'], 'teacher_name'));
    }

    // ── reminders ──────────────────────────────────────────────────────────────

    public function test_adviser_can_remind_a_teacher_for_their_own_section_once_per_day(): void
    {
        Notification::fake();

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $this->mathTeacher->id, 'section_id' => $this->section->id, 'quarter' => 1,
        ])->assertOk()->assertJson(['sent_sections' => 1]);

        Notification::assertSentTo($this->mathTeacher, RequestStatusNotification::class, function ($n) {
            return $n->requestType === 'Class Attendance Reminder' && str_contains((string) $n->remarks, 'Math')
                && $n->url === route('class-records.page.index');
        });
        $reminder = AttendanceReminder::first();
        $this->assertSame($this->adviser->id, $reminder->sent_by);
        $this->assertSame('Math', $reminder->subjects[0]['subject']);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $this->mathTeacher->id, 'section_id' => $this->section->id, 'quarter' => 1,
        ])->assertStatus(422);
        $this->assertSame(1, AttendanceReminder::count());

        $this->assertArrayHasKey($this->mathTeacher->id, $this->matrix()->json('lastReminded'));
    }

    public function test_cannot_remind_someone_who_does_not_teach_the_section(): void
    {
        Notification::fake();
        $bystander = User::factory()->create();

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $bystander->id, 'section_id' => $this->section->id, 'quarter' => 1,
        ])->assertStatus(422);

        Notification::assertNothingSent();
    }

    public function test_cannot_remind_a_teacher_who_is_fully_caught_up(): void
    {
        Notification::fake();

        // Every Mon/Wed from the start of the quarter through Mon 10-06 logged;
        // Wed 10-08 is today, so it is pending rather than missing.
        for ($d = Carbon::parse('2025-08-01'); $d->lte(Carbon::parse('2025-10-06')); $d = $d->addDay()) {
            if (in_array($d->format('l'), ['Monday', 'Wednesday'], true)) {
                $this->log($this->mathQuarter, $d->toDateString(), $this->juan);
            }
        }

        $json = $this->matrix()->json();
        $this->assertSame(0, $json['summary']['missing']);
        $this->assertSame(100, $json['summary']['rate']);

        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $this->mathTeacher->id, 'section_id' => $this->section->id, 'quarter' => 1,
        ])->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertSame(0, AttendanceReminder::count());
    }

    public function test_cannot_remind_for_a_section_you_do_not_have_access_to(): void
    {
        Notification::fake();
        $stranger = $this->makeAdviser($this->makeSection());

        $this->actingAs($stranger)->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $this->mathTeacher->id, 'section_id' => $this->section->id, 'quarter' => 1,
        ])->assertForbidden();

        Notification::assertNothingSent();
    }

    public function test_coordinator_reminds_once_across_all_their_sections(): void
    {
        Notification::fake();
        $second = $this->makeSection();
        $this->schedule($second, $this->math, $this->mathTeacher, ['Monday']);

        $this->actingAs($this->coordinator())->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $this->mathTeacher->id, 'quarter' => 1,
        ])->assertOk()->assertJson(['sent_sections' => 2]);

        Notification::assertSentToTimes($this->mathTeacher, RequestStatusNotification::class, 1);
        $this->assertSame(2, AttendanceReminder::count());
    }

    // ── Science Core / elective classes (shared, counted per originating homeroom) ──

    /** A SCI- class with one student from each given homeroom; returns [quarter, teacher, subject, students[]]. */
    private function sharedClass(array $homerooms, array $days = ['Monday'], bool $scheduled = true): array
    {
        $synthetic = Section::create([
            'levelid' => 8, 'sectionname' => 'SCI-BIO-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $teacher = User::factory()->create(['name' => 'Mr. Bio']);
        $subject = $this->makeSubject('Biology 3', 'science_core');
        if ($scheduled) {
            $this->schedule($synthetic, $subject, $teacher, $days);
        }
        $quarter = $this->classRecordQuarter($synthetic, $subject, $teacher);

        $students = [];
        foreach ($homerooms as $homeroom) {
            $student = $homeroom->id === $this->section->id ? $this->juan : $this->enroll($homeroom);
            ClassRecordStudent::create([
                'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
                'family_name' => 'X', 'given_name' => 'Y', 'sequence_number' => 1, 'is_active' => true,
            ]);
            $students[$homeroom->id] = $student;
        }

        return [$quarter, $teacher, $subject, $students];
    }

    private function sharedRow(array $json): ?array
    {
        return collect($json['subjects'])->firstWhere('shared', 'science_core');
    }

    public function test_a_shared_class_is_counted_in_every_homeroom_its_students_come_from_but_not_others(): void
    {
        $other = $this->makeSection();
        $unrelated = $this->makeSection();
        $this->enroll($unrelated);
        $this->sharedClass([$this->section, $other]);

        $mine = $this->sharedRow($this->matrix()->json());
        $this->assertSame('Biology 3', $mine['subject_name']);
        $this->assertSame('Science Core', $mine['class_label']);
        $this->assertSame(1, $mine['members']);

        $theirs = $this->sharedRow($this->matrix($other, $this->makeAdviser($other))->json());
        $this->assertNotNull($theirs);

        $this->assertNull($this->sharedRow($this->matrix($unrelated, $this->makeAdviser($unrelated))->json()));
    }

    public function test_shared_class_is_judged_on_this_homerooms_own_students(): void
    {
        $other = $this->makeSection();
        [$quarter, , , $students] = $this->sharedClass([$this->section, $other]);

        // The teacher logs Monday 10-06 for the OTHER homeroom's student only.
        $this->log($quarter, '2025-10-06', $students[$other->id]);

        $mine = $this->matrix()->json();
        $row = $this->sharedRow($mine);
        $this->assertSame('missing', $mine['cells'][$row['key']]['2025-10-06']);
        $this->assertContains('Biology 3 (Science Core)', array_column($mine['byDate']['2025-10-06']['missing'], 'subject'));

        $theirs = $this->matrix($other, $this->makeAdviser($other))->json();
        $this->assertSame('logged', $theirs['cells'][$this->sharedRow($theirs)['key']]['2025-10-06']);
    }

    public function test_homeroom_prefill_does_not_count_for_a_shared_class(): void
    {
        [$quarter, , , $students] = $this->sharedClass([$this->section]);
        $this->log($quarter, '2025-10-06', $students[$this->section->id], true);

        $json = $this->matrix()->json();

        $this->assertSame('missing', $json['cells'][$this->sharedRow($json)['key']]['2025-10-06']);
    }

    public function test_a_shared_class_without_a_schedule_is_listed_as_unchecked_not_counted(): void
    {
        $this->sharedClass([$this->section], ['Monday'], false);

        $json = $this->matrix()->json();

        $this->assertNull($this->sharedRow($json));
        $this->assertSame([['subject_name' => 'Biology 3', 'class_label' => 'Science Core', 'members' => 1]], $json['unscheduledShared']);
    }

    public function test_a_shared_class_already_on_the_homerooms_own_schedule_is_not_counted_twice(): void
    {
        [, $teacher, $subject] = $this->sharedClass([$this->section]);
        $this->schedule($this->section, $subject, $teacher, ['Monday']);

        $json = $this->matrix()->json();

        $this->assertCount(1, array_filter($json['subjects'], fn ($r) => $r['subject_name'] === 'Biology 3'));
    }

    /** A second class record (e.g. an archived leftover) for the same shared class, with the same student active in it. */
    private function duplicateRecord(Section $synthetic, $subject, User $teacher, $student, string $status): ClassRecordQuarter
    {
        $quarter = $this->classRecordQuarter($synthetic, $subject, $teacher);
        $quarter->classRecord()->update(['status' => $status]);
        ClassRecordStudent::create([
            'class_record_quarter_id' => $quarter->id, 'student_id' => $student->id,
            'family_name' => 'X', 'given_name' => 'Y', 'sequence_number' => 1, 'is_active' => true,
        ]);

        return $quarter;
    }

    // ── duplicate class records (ERR-2026-0194 / ERR-2026-0195) ────────────────

    public function test_a_shared_class_with_two_records_is_listed_once_not_doubled(): void
    {
        [$quarter, $teacher, $subject, $students] = $this->sharedClass([$this->section]);
        $this->duplicateRecord($quarter->classRecord->section, $subject, $teacher, $students[$this->section->id], 'archived');

        $json = $this->matrix()->json();

        $this->assertCount(1, array_filter($json['subjects'], fn ($r) => $r['subject_name'] === 'Biology 3'));
        $this->assertSame([], $json['unscheduledShared']);
    }

    public function test_attendance_logged_on_either_duplicate_record_counts_as_logged(): void
    {
        [$live, $teacher, $subject, $students] = $this->sharedClass([$this->section]);
        $old = $this->duplicateRecord($live->classRecord->section, $subject, $teacher, $students[$this->section->id], 'archived');

        // Mon 10-06 logged only on the old record, Mon 09-29 only on the live one.
        $this->log($old, '2025-10-06', $students[$this->section->id]);
        $this->log($live, '2025-09-29', $students[$this->section->id]);

        $json = $this->matrix()->json();
        $row = $this->sharedRow($json);

        $this->assertSame('logged', $json['cells'][$row['key']]['2025-10-06']);
        $this->assertSame('logged', $json['cells'][$row['key']]['2025-09-29']);
    }

    public function test_coordinator_overview_counts_a_shared_class_once_per_teacher(): void
    {
        $other = $this->makeSection();
        $this->sharedClass([$this->section, $other]);

        $json = $this->actingAs($this->coordinator())->getJson(route('homeroom-attendance.compliance.overview', ['quarter' => 1]))
            ->assertOk()->json();

        // Every Monday from Aug 1 through Oct 6 (Oct 8, a Wednesday, is irrelevant; Monday 10-13 is future).
        $mondays = 0;
        for ($d = Carbon::parse('2025-08-01'); $d->lte(Carbon::parse('2025-10-08')); $d = $d->addDay()) {
            $mondays += $d->isMonday() ? 1 : 0;
        }

        $bio = collect($json['teachers'])->firstWhere('teacher_name', 'Mr. Bio');
        $this->assertSame($mondays, $bio['missing']);                // not 2 × $mondays
        $this->assertStringContainsString('shared by 2 homerooms', $bio['classes'][0]['section']);

        // Each homeroom's own row still counts the class in full.
        $sectionRow = collect($json['sections'])->firstWhere('section_id', $other->id);
        $this->assertSame($mondays, $sectionRow['missing']);
    }

    public function test_one_reminder_line_for_a_shared_class_across_homerooms(): void
    {
        Notification::fake();
        $other = $this->makeSection();
        [, $teacher] = $this->sharedClass([$this->section, $other]);

        $this->actingAs($this->coordinator())->postJson(route('homeroom-attendance.compliance.remind'), [
            'teacher_id' => $teacher->id, 'quarter' => 1,
        ])->assertOk()->assertJson(['sent_sections' => 2]);

        Notification::assertSentToTimes($teacher, RequestStatusNotification::class, 1);
        Notification::assertSentTo($teacher, RequestStatusNotification::class, fn ($n) => substr_count((string) $n->remarks, 'Biology 3') === 1);
        $this->assertSame(2, AttendanceReminder::where('teacher_id', $teacher->id)->count());
    }

    // ── Subject Attendance Monitor: waivers, 5 PM job, escalation, report ──────

    private function waive(User $as, array $dates, ?int $subjectId = null, ?Section $section = null)
    {
        return $this->actingAs($as)->postJson(route('homeroom-attendance.monitor.waive'), [
            'section_id' => ($section ?? $this->section)->id, 'teacher_id' => $this->mathTeacher->id,
            'subject_id' => $subjectId, 'dates' => $dates, 'reason' => 'Approved sick leave',
        ]);
    }

    private function runJob(bool $dry = false, string $at = '2025-10-08 17:00:00'): array
    {
        return app(ComplianceReminderService::class)->run($this->sy, $this->term, $dry, CarbonImmutable::parse($at));
    }

    public function test_excused_meetings_leave_the_missing_count_and_the_rate(): void
    {
        $before = $this->matrix()->json();

        $this->waive($this->adviser, ['2025-10-06', '2025-10-01'], $this->math->id)->assertOk();

        $json = $this->matrix()->json();
        $this->assertSame('waived', $this->cellState($json, '2025-10-06'));
        $this->assertSame($before['summary']['missing'] - 2, $json['summary']['missing']);
        $this->assertSame(2, $json['summary']['waived']);
        $this->assertCount(2, $json['waivers']);
        $this->assertSame('Approved sick leave', $json['waivers'][0]['reason']);
    }

    public function test_a_waiver_can_be_removed_and_the_meeting_counts_again(): void
    {
        $this->waive($this->adviser, ['2025-10-06'], $this->math->id)->assertOk();
        $id = ComplianceWaiver::first()->id;

        $this->actingAs($this->adviser)->deleteJson(route('homeroom-attendance.monitor.unwaive', $id))->assertOk();

        $this->assertSame('missing', $this->cellState($this->matrix()->json(), '2025-10-06'));
    }

    public function test_an_adviser_cannot_waive_or_unwaive_in_another_section(): void
    {
        $other = $this->makeSection();
        $this->waive($this->adviser, ['2025-10-06'], null, $other)->assertForbidden();

        $this->waive($this->adviser, ['2025-10-06'], $this->math->id)->assertOk();
        $stranger = $this->makeAdviser($other);
        $this->actingAs($stranger)->deleteJson(route('homeroom-attendance.monitor.unwaive', ComplianceWaiver::first()->id))->assertForbidden();
        $this->assertSame(1, ComplianceWaiver::count());
    }

    public function test_the_five_pm_job_sends_one_consolidated_reminder_by_bell_and_email(): void
    {
        Notification::fake();
        Mail::fake();

        $result = $this->runJob();

        $this->assertCount(1, $result['teachers']);
        Notification::assertSentToTimes($this->mathTeacher, RequestStatusNotification::class, 1);
        Notification::assertSentTo($this->mathTeacher, RequestStatusNotification::class, fn ($n) => $n->url === route('class-records.page.index'));
        Mail::assertSent(SubjectAttendanceReminderMail::class, fn ($m) => $m->hasTo($this->mathTeacher->email) && $m->actionUrl === route('class-records.page.index'));
        $row = AttendanceReminder::where('teacher_id', $this->mathTeacher->id)->where('source', 'auto')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->sent_by);
    }

    public function test_dry_run_sends_and_records_nothing(): void
    {
        Notification::fake();
        Mail::fake();

        $result = $this->runJob(dry: true);

        $this->assertCount(1, $result['teachers']);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame(0, AttendanceReminder::count());
    }

    public function test_the_job_skips_a_teacher_already_reminded_today_by_hand(): void
    {
        Notification::fake();
        Mail::fake();
        AttendanceReminder::create([
            'section_id' => $this->section->id, 'teacher_id' => $this->mathTeacher->id, 'sent_by' => $this->adviser->id,
            'source' => 'manual', 'subjects' => [], 'sent_at' => '2025-10-08 09:00:00',
        ]);

        $result = $this->runJob();

        $this->assertSame([], $result['teachers']);
        Notification::assertNotSentTo($this->mathTeacher, RequestStatusNotification::class);
    }

    public function test_the_job_does_not_run_on_weekends_or_when_switched_off(): void
    {
        Notification::fake();
        Mail::fake();

        $this->assertSame('Not a school day.', $this->runJob(false, '2025-10-11 17:00:00')['skipped']);

        AttendanceSetting::create(['setting_key' => AttendanceSetting::COMPLIANCE_REMINDERS_KEY, 'value' => ['enabled' => false]]);
        $this->assertStringContainsString('turned off', $this->runJob()['skipped']);
        Notification::assertNothingSent();
    }

    public function test_min_missing_setting_holds_back_reminders(): void
    {
        Notification::fake();
        Mail::fake();
        AttendanceSetting::create(['setting_key' => AttendanceSetting::COMPLIANCE_REMINDERS_KEY, 'value' => ['min_missing' => 999]]);

        $this->assertSame([], $this->runJob()['teachers']);
        Notification::assertNotSentTo($this->mathTeacher, RequestStatusNotification::class);
    }

    public function test_excused_meetings_are_not_reminded(): void
    {
        Notification::fake();
        Mail::fake();
        $all = collect($this->matrix()->json('dates'))->filter(fn ($d) => in_array(Carbon::parse($d)->format('l'), ['Monday', 'Wednesday']) && $d < '2025-10-08')->values()->all();
        $this->waive($this->adviser, $all, $this->math->id)->assertOk();

        $this->assertSame([], $this->runJob()['teachers']);
    }

    public function test_adviser_is_alerted_after_consecutive_missed_meetings_but_not_every_day(): void
    {
        Notification::fake();
        Mail::fake();

        $first = $this->runJob();
        $this->assertCount(1, $first['escalations']);
        Notification::assertSentTo($this->adviser, RequestStatusNotification::class, fn ($n) => $n->requestType === 'Subject Attendance Alert');
        $this->assertSame(1, AttendanceReminder::where('source', 'escalation')->count());

        $this->runJob(false, '2025-10-09 17:00:00');
        $this->assertSame(1, AttendanceReminder::where('source', 'escalation')->count(), 'cooldown prevents a daily repeat');
    }

    public function test_no_alert_below_the_escalation_threshold(): void
    {
        Notification::fake();
        Mail::fake();
        // Log everything except the last two Math meetings.
        foreach (collect($this->matrix()->json('dates'))->filter(fn ($d) => in_array(Carbon::parse($d)->format('l'), ['Monday', 'Wednesday']) && $d < '2025-10-06') as $d) {
            $this->log($this->mathQuarter, $d, $this->juan);
        }

        $result = $this->runJob();

        $this->assertSame([], $result['escalations']);
        $this->assertCount(1, $result['teachers']);   // still reminded
    }

    public function test_adviser_generates_pdf_and_excel_for_own_section_only(): void
    {
        $url = fn (array $p) => route('homeroom-attendance.monitor.report', $p);

        $pdf = $this->actingAs($this->adviser)->get($url(['section' => $this->section->id, 'quarter' => 1, 'format' => 'pdf']));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());

        $this->actingAs($this->adviser)->get($url(['section' => $this->section->id, 'quarter' => 1, 'format' => 'xlsx', 'from' => '2025-10-01', 'to' => '2025-10-08']))
            ->assertOk();

        $other = $this->makeSection();
        $this->actingAs($this->adviser)->get($url(['section' => $other->id, 'quarter' => 1, 'format' => 'pdf']))->assertForbidden();
    }

    public function test_monitor_page_and_data_load_for_an_adviser(): void
    {
        $this->actingAs($this->adviser)->get(route('homeroom-attendance.monitor'))->assertOk();

        $json = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.monitor.data', ['section' => $this->section->id, 'quarter' => 1]))
            ->assertOk()->json();
        $this->assertSame('Ms. Math', $json['teachers'][0]['name']);
        $this->assertGreaterThan(0, $json['teachers'][0]['missing']);
    }

    public function test_waiver_guards_self_excuse_unscheduled_teachers_and_wrong_subjects(): void
    {
        // An adviser who also teaches the subject cannot excuse themselves.
        $this->schedule($this->section, $this->math, $this->adviser, ['Tuesday']);
        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.monitor.waive'), [
            'section_id' => $this->section->id, 'teacher_id' => $this->adviser->id,
            'subject_id' => $this->math->id, 'dates' => ['2025-10-07'], 'reason' => 'Approved sick leave',
        ])->assertForbidden();

        // A teacher with no class in the section.
        $stranger = User::factory()->create();
        $this->actingAs($this->adviser)->postJson(route('homeroom-attendance.monitor.waive'), [
            'section_id' => $this->section->id, 'teacher_id' => $stranger->id, 'dates' => ['2025-10-06'], 'reason' => 'Approved sick leave',
        ])->assertStatus(422);

        // A subject that teacher does not teach here.
        $this->waive($this->adviser, ['2025-10-06'], $this->makeSubject('Art')->id)->assertStatus(422);
        $this->assertSame(0, ComplianceWaiver::count());

        // A coordinator may.
        $this->actingAs($this->coordinator())->postJson(route('homeroom-attendance.monitor.waive'), [
            'section_id' => $this->section->id, 'teacher_id' => $this->mathTeacher->id, 'subject_id' => $this->math->id,
            'dates' => ['2025-10-06'], 'reason' => 'Approved sick leave',
        ])->assertOk();
    }
}
