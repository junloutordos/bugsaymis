<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityAttendanceDay;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\MonthlyReport;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\ActivityAttendanceService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\AmsActivityHomeroomSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * SWR-2026-0045: attendance the organiser records in AMS (yes/no per student) must reach the adviser's Homeroom
 * Activities attendance, so a student marked absent can request a Class Admission Slip.
 */
class AmsActivitySyncTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const DATE = '2026-11-20';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
    }

    private function student(): Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);

        return $s;
    }

    private function activity(string $start = self::DATE, ?string $end = null): Activity
    {
        return Activity::create([
            'user_id' => User::factory()->create()->id, 'title' => 'Intramurals',
            'activity_type' => Activity::TYPE_IN_HOUSE, 'start_date' => $start, 'end_date' => $end ?? $start,
        ]);
    }

    private function amsRow(Activity $a, Student $s, string $attended): ActivityStudentAttendance
    {
        return ActivityStudentAttendance::create(['activity_id' => $a->id, 'participant_id' => $s->id, 'attended' => $attended]);
    }

    private function amsOwner(): User
    {
        $permission = \App\Models\Permission::firstOrCreate(['name' => 'activities.manage'], ['module' => 'Activities', 'description' => 'activities.manage']);
        $role = \App\Models\Role::create(['name' => 'AMS Owner '.uniqid()]);
        $role->permissions()->attach($permission);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->roles()->attach($role);

        return $user;
    }

    private function sync(Activity $a): void
    {
        app(AmsActivityHomeroomSync::class)->sync($a, User::factory()->create()->id);
    }

    private function pending(Student $s)
    {
        return app(AdmissionSlipService::class)->pendingForStudent($s->id);
    }

    /** An activity only some of the section joined: the bystander keeps Daily Attendance from mirroring. */
    private function partialActivity(): array
    {
        $this->student(); // bystander, not on AMS
        $a = $this->activity();
        $absent = $this->student();
        $present = $this->student();
        $this->amsRow($a, $absent, 'no');
        $this->amsRow($a, $present, 'yes');

        return [$a, $absent, $present];
    }

    public function test_an_ams_absence_becomes_a_pending_activity_slip_item(): void
    {
        [$a, $absent, $present] = $this->partialActivity();

        $this->sync($a);

        $log = ActivityLog::where('ams_activity_id', $a->id)->firstOrFail();
        $this->assertSame($this->section->id, $log->section_id);
        $this->assertSame(self::DATE, $log->activity_date->toDateString());
        $this->assertSame('whole', $log->session);
        $this->assertTrue((bool) $log->ams_synced);
        $this->assertSame('Intramurals', $log->title);

        $rec = ActivityRecord::where('student_id', $absent->id)->firstOrFail();
        $this->assertSame(['absent', 'absent'], [$rec->am_status, $rec->pm_status]);
        $this->assertSame(['present', 'present'], ActivityRecord::where('student_id', $present->id)->get(['am_status', 'pm_status'])->map(fn ($r) => [$r->am_status, $r->pm_status])->first());

        $items = $this->pending($absent);
        $this->assertCount(1, $items);
        $this->assertSame('activity_absence', $items[0]['infraction_type']);
        $this->assertCount(0, $this->pending($present));
    }

    public function test_whole_section_activity_gives_one_whole_day_absence_item(): void
    {
        $a = $this->activity();
        $absent = $this->student();
        $present = $this->student();
        $this->amsRow($a, $absent, 'no');
        $this->amsRow($a, $present, 'yes');

        $this->sync($a);

        $this->assertCount(1, $this->pending($absent));
        $this->assertCount(0, $this->pending($present));
    }

    public function test_nothing_is_synced_until_someone_is_marked_attended(): void
    {
        $this->student();
        $a = $this->activity();
        $this->amsRow($a, $this->student(), 'no');
        $this->amsRow($a, $this->student(), 'no');

        $this->sync($a);

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_an_adviser_log_for_the_same_activity_is_never_touched(): void
    {
        [$a, $absent] = $this->partialActivity();
        $log = ActivityLog::create([
            'section_id' => $this->section->id, 'title' => 'By adviser', 'activity_date' => self::DATE,
            'session' => 'am', 'ams_activity_id' => $a->id, 'created_by' => User::factory()->create()->id,
        ]);
        ActivityRecord::create(['homeroom_activity_log_id' => $log->id, 'student_id' => $absent->id, 'am_status' => 'present', 'pm_status' => 'present']);

        $this->sync($a);

        $this->assertSame(1, ActivityLog::count());
        $this->assertSame('By adviser', $log->fresh()->title);
        $this->assertSame('present', ActivityRecord::where('student_id', $absent->id)->first()->am_status);
    }

    public function test_correcting_ams_attendance_updates_the_synced_log(): void
    {
        [$a, $absent] = $this->partialActivity();
        $this->sync($a);
        $this->assertCount(1, $this->pending($absent));

        ActivityStudentAttendance::where('activity_id', $a->id)->where('participant_id', $absent->id)->update(['attended' => 'yes']);
        $this->sync($a);

        $this->assertSame(1, ActivityLog::count());
        $this->assertCount(0, $this->pending($absent));
        $this->assertSame('present', ActivityRecord::where('student_id', $absent->id)->first()->am_status);
    }

    public function test_a_record_resolved_by_a_slip_is_not_changed(): void
    {
        [$a, $absent] = $this->partialActivity();
        $this->sync($a);
        $rec = ActivityRecord::where('student_id', $absent->id)->first();
        $rec->update(['excused_status' => 'excused']);

        ActivityStudentAttendance::where('activity_id', $a->id)->where('participant_id', $absent->id)->update(['attended' => 'yes']);
        $this->sync($a);

        $this->assertSame('absent', $rec->fresh()->am_status);
    }

    public function test_an_adviser_edit_takes_the_synced_log_over(): void
    {
        [$a, $absent, $present] = $this->partialActivity();
        $this->sync($a);
        $log = ActivityLog::first();
        $rows = ActivityRecord::where('homeroom_activity_log_id', $log->id)->get()
            ->map(fn ($r) => ['student_id' => $r->student_id, 'am_status' => 'present', 'pm_status' => 'present'])->all();

        app(ActivityAttendanceService::class)->update($log, $this->sy->id, 'Intramurals', self::DATE, false, 'whole', User::factory()->create()->id, $rows);
        $this->assertFalse((bool) $log->fresh()->ams_synced);

        ActivityStudentAttendance::where('activity_id', $a->id)->where('participant_id', $absent->id)->update(['attended' => 'no']);
        $this->sync($a);

        $this->assertSame('present', ActivityRecord::where('student_id', $absent->id)->first()->am_status);
    }

    public function test_multi_day_activity_uses_each_days_attendance_and_skips_weekends(): void
    {
        $this->student(); // bystander
        $a = $this->activity('2026-11-19', '2026-11-23'); // Thu..Mon
        $s1 = $this->student();
        $s2 = $this->student();
        $this->amsRow($a, $s1, 'yes');
        $this->amsRow($a, $s2, 'yes');
        foreach (['2026-11-19' => 'yes', '2026-11-20' => 'no', '2026-11-23' => 'yes'] as $d => $v) {
            ActivityAttendanceDay::create(['activity_id' => $a->id, 'participant_type' => 'student', 'participant_id' => $s1->id, 'date' => $d, 'attended' => $v]);
        }
        foreach (['2026-11-19', '2026-11-20', '2026-11-23'] as $d) {
            ActivityAttendanceDay::create(['activity_id' => $a->id, 'participant_type' => 'student', 'participant_id' => $s2->id, 'date' => $d, 'attended' => 'yes']);
        }

        $this->sync($a);

        $this->assertEqualsCanonicalizing(['2026-11-19', '2026-11-20', '2026-11-23'], ActivityLog::all()->map(fn ($l) => $l->activity_date->toDateString())->all());
        $items = $this->pending($s1);
        $this->assertCount(1, $items);
        $this->assertSame('2026-11-20', $items[0]['date']);
        $this->assertCount(0, $this->pending($s2));
    }

    public function test_a_locked_month_is_skipped_without_error(): void
    {
        [$a] = $this->partialActivity();
        MonthlyReport::create([
            'section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'year' => 2026, 'month' => 11,
            'status' => 'submitted',
        ]);

        $this->sync($a);

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_activities_before_the_slip_cutoff_are_not_synced(): void
    {
        $this->student();
        $a = $this->activity('2026-11-10');
        $this->amsRow($a, $this->student(), 'no');
        $this->amsRow($a, $this->student(), 'yes');

        $this->sync($a);

        $this->assertSame(0, ActivityLog::count());
    }

    public function test_students_without_a_current_enrolment_are_ignored(): void
    {
        $a = $this->activity();
        $this->amsRow($a, $this->student(), 'yes');
        $this->amsRow($a, $this->makeStudent(), 'no'); // not enrolled

        $this->sync($a);

        $this->assertSame(0, ActivityRecord::where('am_status', 'absent')->count());
    }

    public function test_saving_section_attendance_in_ams_reaches_the_slip_queue(): void
    {
        $this->student(); // bystander
        $owner = $this->amsOwner();
        $a = Activity::create([
            'user_id' => $owner->id, 'title' => 'Intramurals', 'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => self::DATE, 'end_date' => self::DATE,
        ]);
        $participant = ActivityParticipant::create(['activity_id' => $a->id, 'participant_id' => $this->section->id, 'participant_type' => 'section']);
        $absent = $this->student();
        $present = $this->student();
        $rowA = $this->amsRow($a, $absent, 'no');
        $rowP = $this->amsRow($a, $present, 'no');

        $this->actingAs($owner)->post(route('ams.activities.participants.save-section-attendance', [$a, $participant]), [
            'students' => [
                ['attendance_id' => $rowA->id, 'student_id' => $absent->id, 'attended' => 'no', 'hours_attended' => 0],
                ['attendance_id' => $rowP->id, 'student_id' => $present->id, 'attended' => 'yes', 'hours_attended' => 8],
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertCount(1, $this->pending($absent));
        $this->assertCount(0, $this->pending($present));
    }

    public function test_saving_an_individual_student_in_ams_reaches_the_slip_queue(): void
    {
        $this->student(); // bystander
        $owner = $this->amsOwner();
        $a = Activity::create([
            'user_id' => $owner->id, 'title' => 'Quiz Bee', 'activity_type' => Activity::TYPE_IN_HOUSE,
            'start_date' => self::DATE, 'end_date' => self::DATE,
        ]);
        $absent = $this->student();
        $present = $this->student();
        $this->amsRow($a, $absent, 'no');
        $this->amsRow($a, $present, 'no');
        $p1 = ActivityParticipant::create(['activity_id' => $a->id, 'participant_id' => $absent->id, 'participant_type' => 'student']);
        $p2 = ActivityParticipant::create(['activity_id' => $a->id, 'participant_id' => $present->id, 'participant_type' => 'student']);

        $this->actingAs($owner)->post(route('ams.activities.participants.save-student-attendance', [$a, $p2]), ['attended' => 'yes', 'hours_attended' => 8])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('ams.activities.participants.save-student-attendance', [$a, $p1]), ['attended' => 'no', 'hours_attended' => 0])->assertSessionHas('success');

        $this->assertCount(1, $this->pending($absent));
        $this->assertCount(0, $this->pending($present));
    }
}
