<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\AMS\Activity as AmsActivity;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\HomeroomAttendance\ActivityLog;
use App\Models\HomeroomAttendance\ActivityRecord;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\FlagAttendanceDate;
use App\Models\HomeroomAttendance\FlagAttendanceRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\HomeroomAttendance\ActivityAttendanceService;
use App\Services\HomeroomAttendance\ActivitySourceService;
use App\Services\HomeroomAttendance\AdmissionSlipService;
use App\Services\HomeroomAttendance\DailyGridService;
use App\Services\HomeroomAttendance\MonthlyReportService;
use App\Services\HomeroomAttendance\StudentWhereaboutsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

/**
 * Activity and Flag attendance feeding the rest of Homeroom: the Daily mirror, suspected-cutting detection, the
 * Daily grid markers, the Whereabouts board, the Monthly Report totals and the AMS / day-adjustment prefill.
 */
class ActivityFlagIntegrationTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const DATE = '2025-09-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
    }

    private function enrolledStudent(): Student
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);

        return $s;
    }

    private function log(string $session = 'whole', string $title = 'Field Trip'): ActivityLog
    {
        return ActivityLog::create([
            'section_id' => $this->section->id, 'title' => $title, 'activity_date' => self::DATE,
            'session' => $session, 'created_by' => User::factory()->create()->id,
        ]);
    }

    private function actRecord(ActivityLog $log, Student $s, string $am = 'present', string $pm = 'present'): ActivityRecord
    {
        return ActivityRecord::create([
            'homeroom_activity_log_id' => $log->id, 'student_id' => $s->id, 'am_status' => $am, 'pm_status' => $pm,
        ]);
    }

    private function flagRecord(Student $s, string $event, string $status): FlagAttendanceRecord
    {
        $day = FlagAttendanceDate::firstOrCreate(
            ['section_id' => $this->section->id, 'event_type' => $event, 'date' => self::DATE],
            ['school_year_id' => $this->sy->id, 'taken_by' => User::factory()->create()->id],
        );

        return FlagAttendanceRecord::create(['homeroom_flag_attendance_date_id' => $day->id, 'student_id' => $s->id, 'status' => $status]);
    }

    private function save(array $students, string $session = 'whole'): ActivityLog
    {
        return app(ActivityAttendanceService::class)->record(
            $this->section->id, $this->sy->id, 'Field Trip', self::DATE, false, User::factory()->create()->id,
            collect($students)->map(fn ($s) => ['student_id' => $s->id, 'am_status' => 'present', 'pm_status' => 'present'])->all(),
            $session,
        );
    }

    // ── Daily mirror ─────────────────────────────────────────────────────────

    public function test_a_whole_section_whole_day_activity_mirrors_into_daily(): void
    {
        $a = $this->enrolledStudent();
        $b = $this->enrolledStudent();

        $this->save([$a, $b]);

        $day = AttendanceDate::where('section_id', $this->section->id)->where('date', self::DATE)->first();
        $this->assertNotNull($day);
        $this->assertSame(2, $day->records()->count());
    }

    public function test_a_partial_roster_or_half_day_activity_does_not_mirror(): void
    {
        $a = $this->enrolledStudent();
        $this->enrolledStudent();

        $this->save([$a]);                       // only part of the section joined
        $this->assertSame(0, AttendanceDate::where('section_id', $this->section->id)->count());

        ActivityLog::query()->delete();
        $this->save([$a, $this->enrolledStudent()], 'am');   // half day (and a roster of three, only two logged)
        $this->assertSame(0, AttendanceDate::where('section_id', $this->section->id)->count());
    }

    // ── Cutting detection ────────────────────────────────────────────────────

    public function test_absent_in_class_is_not_suspected_cutting_when_the_student_attended_an_activity(): void
    {
        $at = $this->enrolledStudent();
        $skipped = $this->enrolledStudent();
        foreach ([$at, $skipped] as $s) {
            $this->makeHomeroomRecord($s, self::DATE, 'present');
            $this->makeCutClass($s, self::DATE, 'absent');
        }
        $log = $this->log('whole');
        $this->actRecord($log, $at, 'present', 'present');
        $this->actRecord($log, $skipped, 'absent', 'absent');

        $ids = app(AdmissionSlipService::class)->pending($this->section->id)
            ->where('infraction_type', 'cutting_suspected')->pluck('student_id')->all();

        $this->assertSame([$skipped->id], $ids);
    }

    public function test_a_teacher_cut_class_assertion_is_never_filtered_by_an_activity(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'present');
        $this->makeCutClass($s, self::DATE, 'cut_class');
        $this->actRecord($this->log(), $s, 'present', 'present');

        $this->assertTrue(app(AdmissionSlipService::class)->pending($this->section->id)
            ->contains(fn ($i) => $i['infraction_type'] === 'cut_class' && $i['student_id'] === $s->id));
    }

    public function test_monthly_cutting_incidents_skip_students_at_an_activity(): void
    {
        $at = $this->enrolledStudent();
        $this->makeHomeroomRecord($at, self::DATE, 'present');
        $this->makeCutClass($at, self::DATE, 'absent');
        $this->actRecord($this->log('am'), $at, 'present', 'present');

        $incidents = app(MonthlyReportService::class)->cuttingIncidents(
            $this->section->id, \Carbon\Carbon::parse('2025-09-01'), \Carbon\Carbon::parse('2025-09-30'),
        );

        $this->assertCount(0, $incidents);
    }

    // ── Daily grid markers ───────────────────────────────────────────────────

    public function test_the_daily_grid_marks_flag_and_activity_absences_without_changing_the_status(): void
    {
        $s = $this->enrolledStudent();
        $clean = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'present');
        $this->makeHomeroomRecord($clean, self::DATE, 'present');
        $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $this->flagRecord($s, 'flag_retreat', 'absent');
        $this->flagRecord($clean, 'flag_ceremony', 'present');
        $this->actRecord($this->log('pm'), $s, 'present', 'absent');

        $grid = app(DailyGridService::class)->build($this->section, $this->sy, null);
        $rows = collect($grid['students'])->keyBy('student_id');

        $cell = $rows[$s->id]['cells'][self::DATE];
        $this->assertSame('present', $cell['status']);
        $this->assertEqualsCanonicalizing(['FC', 'FR', 'ACT'], array_column($cell['events'], 'code'));
        $this->assertArrayNotHasKey('events', $rows[$clean->id]['cells'][self::DATE]);
    }

    // ── Whereabouts ──────────────────────────────────────────────────────────

    public function test_whereabouts_lists_events_and_quiets_the_period_alert_for_an_activity(): void
    {
        $s = $this->enrolledStudent();
        $this->makeHomeroomRecord($s, self::DATE, 'present');
        $this->makeCutClass($s, self::DATE, 'absent');
        $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $this->actRecord($this->log('whole', 'Quiz Bee'), $s, 'present', 'present');

        $board = app(StudentWhereaboutsService::class)->forDay(collect([$s]), $this->section->id, $this->sy->id, self::DATE);

        $labels = collect($board[0]['events'])->pluck('label')->all();
        $this->assertEqualsCanonicalizing(['Flag Ceremony', 'Quiz Bee'], $labels);
        $this->assertSame([], array_values(array_filter($board[0]['alerts'], fn ($a) => str_contains($a, 'though present at homeroom'))));
    }

    // ── Monthly report totals ────────────────────────────────────────────────

    public function test_monthly_event_totals_count_flag_absences_tardies_and_missed_activity_sessions(): void
    {
        $s = $this->enrolledStudent();
        $this->flagRecord($s, 'flag_ceremony', 'tardy');
        $this->flagRecord($s, 'flag_retreat', 'absent');
        $this->actRecord($this->log('whole'), $s, 'absent', 'absent');

        $totals = app(MonthlyReportService::class)->eventTotals($this->section->id, 2025, 9);

        $this->assertSame(['flag_absent' => 1, 'flag_tardy' => 1, 'activity_absent' => 2], $totals[$s->id]);
        $this->assertSame([], app(MonthlyReportService::class)->eventTotals($this->section->id, 2025, 10));
    }

    // ── AMS / day-adjustment prefill ─────────────────────────────────────────

    private function amsActivity(Student $joined, string $attended): AmsActivity
    {
        $a = AmsActivity::create([
            'user_id' => User::factory()->create()->id, 'title' => 'Science Fair',
            'start_date' => self::DATE, 'end_date' => self::DATE,
        ]);
        ActivityParticipant::create(['activity_id' => $a->id, 'participant_id' => $this->section->id, 'participant_type' => 'section']);
        ActivityStudentAttendance::create(['activity_id' => $a->id, 'participant_id' => $joined->id, 'attended' => $attended]);

        return $a;
    }

    public function test_ams_options_list_the_activity_and_flag_it_once_logged(): void
    {
        $s = $this->enrolledStudent();
        $ams = $this->amsActivity($s, 'yes');

        $service = app(ActivitySourceService::class);
        $opts = $service->options($this->section, $this->sy->id, self::DATE);
        $this->assertSame([$ams->id], array_column($opts['ams'], 'id'));
        $this->assertFalse($opts['ams'][0]['logged']);

        $log = $this->log();
        $log->update(['ams_activity_id' => $ams->id]);
        $this->assertTrue($service->options($this->section, $this->sy->id, self::DATE)['ams'][0]['logged']);
        $this->assertSame([], $service->options($this->section, $this->sy->id, '2025-09-11')['ams']);
    }

    public function test_ams_prefill_maps_yes_no_to_present_absent_and_never_invents_a_mass_absence(): void
    {
        $here = $this->enrolledStudent();
        $gone = $this->enrolledStudent();
        $ams = $this->amsActivity($here, 'yes');
        ActivityStudentAttendance::create(['activity_id' => $ams->id, 'participant_id' => $gone->id, 'attended' => 'no']);

        $service = app(ActivitySourceService::class);
        $out = $service->prefillFromAms($this->section, $this->sy->id, $ams, self::DATE);
        $this->assertTrue($out['attendance_recorded']);
        $byId = collect($out['rows'])->keyBy('student_id');
        $this->assertSame('present', $byId[$here->id]['am_status']);
        $this->assertSame('absent', $byId[$gone->id]['pm_status']);

        // AMS attendance not taken yet: nobody is "yes", so nobody may come back absent.
        ActivityStudentAttendance::where('activity_id', $ams->id)->update(['attended' => 'no']);
        $blank = $service->prefillFromAms($this->section, $this->sy->id, $ams, self::DATE);
        $this->assertFalse($blank['attendance_recorded']);
        $this->assertSame([], collect($blank['rows'])->where('am_status', 'absent')->all());
    }

    public function test_the_same_ams_activity_cannot_be_logged_twice_for_a_section_and_day(): void
    {
        $s = $this->enrolledStudent();
        $ams = $this->amsActivity($s, 'yes');
        $rows = [['student_id' => $s->id, 'am_status' => 'present', 'pm_status' => 'present']];
        $service = app(ActivityAttendanceService::class);
        $user = User::factory()->create()->id;

        $service->record($this->section->id, $this->sy->id, 'Science Fair', self::DATE, false, $user, $rows, 'whole', $ams->id);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $service->record($this->section->id, $this->sy->id, 'Science Fair', self::DATE, false, $user, $rows, 'whole', $ams->id);
    }
}
