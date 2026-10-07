<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\HomeroomAttendance\AttendanceDate;
use App\Models\HomeroomAttendance\AttendanceRecord;
use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\User;
use App\Services\SCM\ScmDataCollector;
use App\Services\SCM\ScmPacketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScmOverrideCollectorTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private int $sid;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->addSubjectItem('MATH 1', 'math 1');
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->user = User::factory()->create();
    }

    private function override(string $month, string $cat, int $value, array $o = []): ScmAttendanceOverride
    {
        return ScmAttendanceOverride::create($o + ['section_id' => $this->section->id, 'school_year_id' => $this->sy->id,
            'student_id' => $this->sid, 'month' => $month, 'category' => $cat, 'value' => $value, 'reason' => 'No slips in Q1']);
    }

    private function absent(string $date, string $excused = 'unexcused'): void
    {
        $d = AttendanceDate::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'date' => $date, 'taken_by' => $this->user->id]);
        AttendanceRecord::create(['homeroom_attendance_date_id' => $d->id, 'student_id' => $this->sid, 'status' => 'absent', 'excused_status' => $excused]);
    }

    private function student(array $data): array
    {
        return $data['students'][0];
    }

    public function test_override_lowers_points_and_standing_and_flags_the_adjustment(): void
    {
        foreach (['2026-07-06', '2026-07-07', '2026-07-08'] as $d) {
            $this->absent($d);                                                      // 3 unexcused absences = 3.0 pts
        }
        $packet = $this->makeScmPacket();
        $before = $this->student(app(ScmDataCollector::class)->collect($packet));
        $this->assertSame(3.0, $before['unexcused_points']);

        $this->override('2026-07', 'UA', 0);                                       // slips would have excused all three
        $data = app(ScmDataCollector::class)->collect($packet);
        $s = $this->student($data);

        $this->assertSame(0.0, $s['unexcused_points']);
        $this->assertTrue($s['perfect']);
        $this->assertSame('Good Standing', $s['standing']);
        $this->assertSame(0, $s['months']['2026-07']['UA']);
        $this->assertSame([3, 0, 'ALPHA, Al X.'], [$data['adjustments']['attendance'][0]['system'], $data['adjustments']['attendance'][0]['value'], $data['adjustments']['attendance'][0]['name']]);
    }

    public function test_override_can_raise_a_student_to_termination(): void
    {
        $this->override('2026-08', 'UA', 14);

        $s = $this->student(app(ScmDataCollector::class)->collect($this->makeScmPacket()));

        $this->assertSame(14.0, $s['unexcused_points']);
        $this->assertSame('Termination', $s['standing']);
    }

    public function test_q1_override_carries_into_the_q2_year_to_date_but_not_the_q2_month_columns(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);
        $this->override('2026-07', 'UA', 9);

        $s = $this->student(app(ScmDataCollector::class)->collect($this->makeScmPacket(2)));

        $this->assertSame(9.0, $s['unexcused_points']);                            // YTD includes July
        $this->assertArrayNotHasKey('2026-07', $s['months']);                      // Q2 columns stay Q2-only
        $this->assertSame('Probationary', $s['standing']);
    }

    public function test_withdrawn_students_overrides_and_cases_are_ignored(): void
    {
        $gone = $this->makeScmStudent('GONE', 'Gil', 'M');
        $this->enrollScm($gone, null, 'withdrawn');
        ScmAttendanceOverride::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $gone,
            'month' => '2026-07', 'category' => 'UA', 'value' => 9, 'reason' => 'x']);

        $data = app(ScmDataCollector::class)->collect($this->makeScmPacket());

        $this->assertSame([$this->sid], array_column($data['students'], 'id'));
        $this->assertSame([], $data['adjustments']['attendance']);
    }

    public function test_manual_case_reaches_the_student_the_context_and_the_behavior_summary_by_date(): void
    {
        ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'Cutting classes', 'status' => 'resolved', 'action_taken' => 'Counselling', 'reason' => 'Module not live']);
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);

        $q1 = app(ScmPacketService::class)->buildLive($this->makeScmPacket(1));
        $q2 = app(ScmDataCollector::class)->collect($this->makeScmPacket(2));

        $this->assertSame('Cutting classes', $q1['documents']['academic_behavior_summary']['rows'][0]['nature']);
        $this->assertSame(1, $q1['context'][$this->sid]['discipline']);
        $this->assertSame([], $this->student($q2)['cases']);                       // wrong quarter
        $this->assertSame('Cutting classes', $q1['adjustments']['cases'][0]['offense']);
    }

    public function test_submitted_snapshot_is_frozen_but_a_later_live_packet_sees_the_new_override(): void
    {
        $packets = app(ScmPacketService::class);
        $this->override('2026-07', 'UA', 5);
        $q1 = $this->makeScmPacket(1);
        $packets->submit($q1, $this->user->id);

        ScmAttendanceOverride::query()->update(['value' => 1]);                    // edited after submit

        $frozen = $packets->viewModel($q1->fresh());
        $this->assertSame(5, $frozen['adjustments']['attendance'][0]['value']);

        $live = $packets->buildLive($this->makeScmPacket(1, $this->makeScmSection(7)));   // unrelated section: untouched
        $this->assertSame([], $live['adjustments']['attendance']);
        $relive = $packets->buildLive($q1->fresh()->replicate()->fill(['status' => 'draft']));
        $this->assertSame(1, $relive['adjustments']['attendance'][0]['value']);    // live read sees the edit
    }
}
