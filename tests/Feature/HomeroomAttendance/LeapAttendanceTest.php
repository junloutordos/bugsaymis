<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\FacultyLoading\ClassSchedule;
use App\Models\FacultyLoading\Section;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\MonthlyReport;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\StudentWhereaboutsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * SWR-2026-0079 — the LeAP adviser records absences from the section's weekly LeAP Advising block. Stored as a
 * Homeroom activity marked is_leap, so it reaches the Class Admission Slip queue like any activity absence,
 * but attending it never counts as "at an activity" for cutting detection.
 */
class LeapAttendanceTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    /** Fridays; "today" is the second one. */
    private const LAST_WEEK = '2026-12-04';

    private const FRIDAY = '2026-12-11';

    private User $adviser;

    private Student $absentee;

    private Student $attendee;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::FRIDAY.' 16:00:00');
        $this->setUpHomeroom();
        $this->sy->update(['start_date' => '2026-07-01', 'end_date' => '2027-06-30']);

        $this->adviser = User::factory()->create(['email_verified_at' => now()]);
        $this->leapBlock($this->section, $this->adviser);

        $this->absentee = $this->student();
        $this->attendee = $this->student();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_adviser_gets_their_own_leap_section_dated_on_its_last_meeting_day(): void
    {
        $this->leapBlock($this->makeSection('Other-LeAP'), User::factory()->create());
        Carbon::setTestNow('2026-12-10 09:00:00');   // Thursday

        $this->actingAs($this->adviser)->get(route('homeroom-attendance.leap.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('HomeroomAttendance/Leap')
                ->has('sections', 1)
                ->where('sectionId', $this->section->id)
                ->where('date', self::LAST_WEEK)
                ->has('students', 2)
                ->where('logId', null));
    }

    public function test_someone_without_a_leap_block_is_refused_and_non_leap_titles_do_not_count(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->leapBlock($this->makeSection('Consult'), $user, 'LeAP Consultation');

        $this->actingAs($user)->get(route('homeroom-attendance.leap.index'))->assertForbidden();
    }

    public function test_an_absence_becomes_a_pm_leap_activity_and_waits_for_an_admission_slip(): void
    {
        $this->save()->assertSessionHasNoErrors()->assertRedirect();

        $log = ActivityLog::sole();
        $this->assertTrue($log->is_leap);
        $this->assertSame('LeAP Advising', $log->title);
        $this->assertSame('pm', $log->session);
        $this->assertCount(2, $log->records);

        $items = app(AdmissionSlipService::class)->pendingForStudent($this->absentee->id);
        $this->assertSame(['activity_absence'], $items->pluck('infraction_type')->all());
        $this->assertSame(['Activity: LeAP Advising'], $items[0]['subjects']);
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($this->attendee->id));
    }

    public function test_saving_the_same_date_again_corrects_it_instead_of_adding_another(): void
    {
        $this->save();
        $this->save(absent: [])->assertSessionHasNoErrors();

        $this->assertSame(1, ActivityLog::count());
        $this->assertCount(0, app(AdmissionSlipService::class)->pendingForStudent($this->absentee->id));

        $this->actingAs($this->adviser)->get(route('homeroom-attendance.leap.index', ['date' => self::FRIDAY]))
            ->assertInertia(fn ($page) => $page->where('logId', ActivityLog::sole()->id)->has('history', 1));
    }

    public function test_cannot_record_for_another_section_or_a_future_date(): void
    {
        $other = $this->makeSection('Not-mine');
        $this->leapBlock($other, User::factory()->create());

        $this->save(sectionId: $other->id)->assertForbidden();
        $this->save(date: '2026-12-18')->assertSessionHasErrors('date');
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_a_submitted_monthly_report_blocks_that_month(): void
    {
        MonthlyReport::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'month' => 12, 'year' => 2026, 'status' => 'submitted']);

        $this->save()->assertStatus(422);
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_attending_leap_does_not_excuse_a_class_missed_that_day(): void
    {
        $this->makeHomeroomRecord($this->attendee, self::FRIDAY, 'present');
        $this->makeCutClass($this->attendee, self::FRIDAY, 'absent');
        $this->save();

        $items = app(AdmissionSlipService::class)->pendingForStudent($this->attendee->id);
        $this->assertSame(['cutting_suspected'], $items->pluck('infraction_type')->all());

        $day = app(StudentWhereaboutsService::class)->forDay(collect([$this->attendee]), $this->section->id, $this->sy->id, self::FRIDAY);
        $this->assertTrue(collect($day[0]['alerts'])->contains(fn ($a) => str_contains($a, 'though present at homeroom')));
    }

    public function test_the_homeroom_adviser_sees_it_in_activities_but_cannot_change_it(): void
    {
        $this->save();
        $log = ActivityLog::sole();
        $admin = $this->userWith('homeroom-attendance.log', 'homeroom-attendance.admin');

        $this->actingAs($admin)->getJson(route('homeroom-attendance.activities.grid', ['section' => $this->section->id]))
            ->assertOk()->assertJsonPath('activities.0.is_leap', true);
        $this->actingAs($admin)->get(route('homeroom-attendance.activities.edit', $log))->assertForbidden();
        $this->actingAs($admin)->delete(route('homeroom-attendance.activities.destroy', $log))->assertForbidden();
        $this->assertSame(1, ActivityLog::count());
    }

    public function test_the_adviser_can_remove_a_leap_entry_but_not_an_ordinary_activity(): void
    {
        $this->save();
        $ordinary = ActivityLog::create(['section_id' => $this->section->id, 'title' => 'Intramurals', 'activity_date' => self::FRIDAY, 'session' => 'whole', 'created_by' => $this->adviser->id]);

        $this->actingAs($this->adviser)->delete(route('homeroom-attendance.leap.destroy', $ordinary))->assertNotFound();
        $this->actingAs($this->adviser)->delete(route('homeroom-attendance.leap.destroy', ActivityLog::where('is_leap', true)->sole()))->assertRedirect();

        $this->assertSame(['Intramurals'], ActivityLog::pluck('title')->all());
    }

    public function test_the_menu_flag_is_on_only_for_leap_advisers(): void
    {
        $this->actingAs($this->adviser)->get(route('homeroom-attendance.leap.index'))
            ->assertInertia(fn ($page) => $page->where('isLeapAdviser', true));

        $admin = $this->userWith('homeroom-attendance.admin');
        $this->actingAs($admin)->get(route('homeroom-attendance.leap.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isLeapAdviser', false)->has('sections', 1));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function leapBlock(Section $section, User $adviser, string $title = 'LeAP Advising'): void
    {
        ClassSchedule::create([
            'user_id' => $adviser->id, 'section_id' => $section->id, 'school_year_id' => $this->sy->id,
            'academic_term_id' => $this->term->id, 'entry_type' => 'non_teaching', 'title' => $title, 'category' => 'advising',
            'day_of_week' => 'Friday', 'start_time' => '14:50:00', 'end_time' => '15:40:00', 'status' => 'active',
        ]);
    }

    private function student(): Student
    {
        $student = $this->makeStudent();
        $this->enrollInHomeroom($student);

        return $student;
    }

    private function save(?array $absent = null, ?int $sectionId = null, string $date = self::FRIDAY)
    {
        $absent ??= [$this->absentee->id];

        return $this->actingAs($this->adviser)->post(route('homeroom-attendance.leap.store'), [
            'section_id' => $sectionId ?? $this->section->id,
            'date' => $date,
            'rows' => collect([$this->absentee, $this->attendee])->map(fn (Student $s) => [
                'student_id' => $s->id,
                'status' => in_array($s->id, $absent, true) ? 'absent' : 'present',
            ])->all(),
        ]);
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'LeAP Test '.uniqid()]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'HomeroomAttendance', 'description' => $name]));
        }
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user->fresh();
    }
}
