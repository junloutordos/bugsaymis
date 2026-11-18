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

class ActivityAttendanceEditTest extends TestCase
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

    private function payload(ActivityLog $log, array $over = []): array
    {
        return $over + [
            'title' => $log->title, 'activity_date' => $log->activity_date->toDateString(),
            'is_off_campus' => false, 'session' => $log->session,
            'rows' => [
                ['student_id' => $this->juan->id, 'included' => true, 'am_status' => 'present', 'pm_status' => 'present'],
                ['student_id' => $this->ana->id, 'included' => true, 'am_status' => 'present', 'pm_status' => 'present'],
            ],
        ];
    }

    /** $wholeSection: also log Ana, so the activity covers the full roster (only then does it mirror into Daily). */
    private function logActivity(string $date = '2025-10-06', string $session = 'whole', bool $wholeSection = false): ActivityLog
    {
        $rows = [['student_id' => $this->juan->id, 'am_status' => 'present', 'pm_status' => 'absent']];
        if ($wholeSection) {
            $rows[] = ['student_id' => $this->ana->id, 'am_status' => 'present', 'pm_status' => 'present'];
        }

        $this->actingAs($this->adviser)->post(route('homeroom-attendance.activities.store'), [
            'section_id' => $this->section->id, 'title' => 'Intramurals', 'activity_date' => $date, 'session' => $session,
            'rows' => $rows,
        ])->assertSessionHasNoErrors();

        return ActivityLog::latest('id')->first();
    }

    public function test_adviser_can_edit_title_date_and_statuses(): void
    {
        $log = $this->logActivity();

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, [
            'title' => 'Intramurals Day 1', 'activity_date' => '2025-10-07',
            'rows' => [
                ['student_id' => $this->juan->id, 'included' => true, 'am_status' => 'absent', 'pm_status' => 'present'],
            ],
        ]))->assertRedirect();

        $log->refresh();
        $this->assertSame('Intramurals Day 1', $log->title);
        $this->assertSame('2025-10-07', $log->activity_date->toDateString());
        $this->assertSame($this->adviser->id, $log->updated_by);
        $rec = $log->records()->where('student_id', $this->juan->id)->first();
        $this->assertSame(['absent', 'present'], [$rec->am_status, $rec->pm_status]);
    }

    public function test_late_enrolled_student_can_be_added_and_a_student_removed(): void
    {
        $log = $this->logActivity();   // only Juan logged
        $this->assertSame(1, $log->records()->count());

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, [
            'rows' => [
                ['student_id' => $this->juan->id, 'included' => false, 'am_status' => 'present', 'pm_status' => 'present'],
                ['student_id' => $this->ana->id, 'included' => true, 'am_status' => 'present', 'pm_status' => 'absent'],
            ],
        ]))->assertRedirect();

        $this->assertSame([$this->ana->id], $log->records()->pluck('student_id')->all());
    }

    public function test_student_outside_the_roster_is_rejected(): void
    {
        $log = $this->logActivity();
        $stranger = DB::table('students')->insertGetId(['lastname' => 'X', 'firstname' => 'Y', 'middlename' => '', 'sex' => 'M', 'batch' => '2026']);

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, [
            'rows' => [['student_id' => $stranger, 'included' => true, 'am_status' => 'present', 'pm_status' => 'present']],
        ]))->assertStatus(422);
    }

    public function test_half_day_activity_counts_only_the_held_session_in_grid_and_totals(): void
    {
        $log = $this->logActivity('2025-10-06', 'am');   // Juan: AM present, PM absent (ignored)

        $json = $this->actingAs($this->adviser)->getJson(route('homeroom-attendance.activities.grid', [
            'section' => $this->section->id, 'quarter' => 1,
        ]))->assertOk()->json();

        $juan = collect($json['students'])->firstWhere('student_id', $this->juan->id);
        $this->assertSame(['am' => 'present', 'pm' => null, 'remarks' => null, 'excused' => 'n_a'], $juan['cells'][$log->id]);
        $this->assertSame(['attended' => 1, 'missed' => 0], $juan['totals']);
        $this->assertSame('am', $json['activities'][0]['session']);
    }

    public function test_invalid_session_is_rejected(): void
    {
        $log = $this->logActivity();

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, ['session' => 'noon']))
            ->assertSessionHasErrors('session');
    }

    public function test_whole_day_activity_mirrors_to_daily_and_edit_resyncs_it(): void
    {
        $log = $this->logActivity('2025-10-06', 'whole', true);   // Juan AM present, PM absent -> present
        $day = AttendanceDate::where('section_id', $this->section->id)->where('date', '2025-10-06')->first();
        $this->assertNotNull($day);

        // Move to another date, both sessions absent.
        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, [
            'activity_date' => '2025-10-07',
            'rows' => [
                ['student_id' => $this->juan->id, 'included' => true, 'am_status' => 'absent', 'pm_status' => 'absent'],
                ['student_id' => $this->ana->id, 'included' => true, 'am_status' => 'present', 'pm_status' => 'present'],
            ],
        ]))->assertRedirect();

        $this->assertNull(AttendanceDate::where('section_id', $this->section->id)->where('date', '2025-10-06')->first());
        $new = AttendanceDate::where('section_id', $this->section->id)->where('date', '2025-10-07')->first();
        $this->assertSame('absent', $new->records()->where('student_id', $this->juan->id)->first()->status);
    }

    public function test_half_day_activity_does_not_create_a_daily_record(): void
    {
        $this->logActivity('2025-10-06', 'pm');

        $this->assertSame(0, AttendanceDate::where('section_id', $this->section->id)->count());
    }

    public function test_changing_a_whole_day_activity_to_half_day_removes_its_mirror(): void
    {
        $log = $this->logActivity('2025-10-06', 'whole', true);
        $this->assertSame(1, AttendanceDate::where('section_id', $this->section->id)->count());

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, ['session' => 'am']))
            ->assertRedirect();

        $this->assertSame(0, AttendanceDate::where('section_id', $this->section->id)->count());
    }

    public function test_independent_daily_attendance_is_never_touched(): void
    {
        $day = $this->homeroomDay('2025-10-06', [$this->juan->id => 'tardy']);
        $log = $this->logActivity('2025-10-06');   // no mirror: Daily already existed

        $this->actingAs($this->adviser)->delete(route('homeroom-attendance.activities.destroy', $log))->assertRedirect();

        $this->assertSame('tardy', $day->records()->first()->status);
    }

    public function test_delete_removes_the_activity_and_its_mirror(): void
    {
        $log = $this->logActivity('2025-10-06');

        $this->actingAs($this->adviser)->delete(route('homeroom-attendance.activities.destroy', $log))->assertRedirect();

        $this->assertNull(ActivityLog::find($log->id));
        $this->assertSame(0, ActivityRecord::count());
        $this->assertSame(0, AttendanceDate::where('section_id', $this->section->id)->count());
    }

    public function test_submitted_monthly_report_blocks_edit_and_delete(): void
    {
        $log = $this->logActivity('2025-10-06');
        DB::table('homeroom_monthly_reports')->insert([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'month' => 10, 'year' => 2025,
            'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log, ['title' => 'Changed']))
            ->assertStatus(422);
        $this->actingAs($this->adviser)->delete(route('homeroom-attendance.activities.destroy', $log))->assertStatus(422);
        $this->assertSame('Intramurals', $log->fresh()->title);
    }

    public function test_adviser_of_another_section_cannot_edit_or_delete(): void
    {
        $log = $this->logActivity();
        $other = Section::create([
            'levelid' => 9, 'sectionname' => 'Ruby-'.uniqid(), 'syid' => $this->sy->id,
            'school_year_id' => $this->sy->id, 'is_active' => true,
        ]);
        $outsider = $this->makeAdviser($other);

        $this->actingAs($outsider)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log))->assertForbidden();
        $this->actingAs($outsider)->delete(route('homeroom-attendance.activities.destroy', $log))->assertForbidden();
        $this->actingAs($outsider)->get(route('homeroom-attendance.activities.edit', $log))->assertForbidden();
    }

    public function test_activity_from_a_past_school_year_is_read_only(): void
    {
        $log = $this->logActivity();
        $log->update(['activity_date' => '2024-10-06']);

        $this->actingAs($this->adviser)->put(route('homeroom-attendance.activities.update', $log), $this->payload($log))->assertForbidden();
    }

    public function test_edit_page_lists_roster_with_unlogged_students_flagged(): void
    {
        $log = $this->logActivity();

        $this->actingAs($this->adviser)->get(route('homeroom-attendance.activities.edit', $log))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('HomeroomAttendance/Activities/Edit')
                ->has('students', 2)
                ->where('students.0.included', true)
                ->where('students.1.included', false));
    }

    private function submittedReport(?User $by = null): \App\Models\HomeroomAttendance\MonthlyReport
    {
        return \App\Models\HomeroomAttendance\MonthlyReport::create([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'year' => 2025, 'month' => 9,
            'status' => 'submitted', 'submitted_by' => ($by ?? $this->adviser)->id, 'submitted_at' => now(),
            'coordinator_remarks' => 'Earlier note',
        ]);
    }

    public function test_submitter_can_cancel_a_submitted_report_back_to_draft(): void
    {
        $report = $this->submittedReport();

        $this->actingAs($this->adviser)
            ->post(route('homeroom-attendance.monthly-report.cancel', $report))
            ->assertRedirect();

        $report->refresh();
        $this->assertSame('draft', $report->status);
        $this->assertNull($report->submitted_by);
        $this->assertNull($report->submitted_at);
        $this->assertSame('Earlier note', $report->coordinator_remarks);

        // Lock lifts and the adviser can resubmit after regenerating.
        app(MonthlyReportService::class)->generate($this->section->id, $this->sy->id, 2025, 9);
        $this->actingAs($this->adviser)->post(route('homeroom-attendance.monthly-report.submit', $report))->assertRedirect();
        $this->assertSame('submitted', $report->fresh()->status);
    }

    public function test_cancel_is_rejected_unless_the_report_is_submitted(): void
    {
        foreach (['draft', 'approved'] as $status) {
            $report = $this->submittedReport();
            $report->update(['status' => $status]);

            $this->actingAs($this->adviser)
                ->post(route('homeroom-attendance.monthly-report.cancel', $report))
                ->assertStatus(422);

            $this->assertSame($status, $report->fresh()->status);
            $report->delete();
        }
    }

    public function test_only_the_submitter_or_admin_can_cancel(): void
    {
        $report = $this->submittedReport($this->adviser);
        $coAdviser = $this->makeAdviser($this->section);

        $this->actingAs($coAdviser)
            ->post(route('homeroom-attendance.monthly-report.cancel', $report))
            ->assertForbidden();
        $this->assertSame('submitted', $report->fresh()->status);
    }
}
