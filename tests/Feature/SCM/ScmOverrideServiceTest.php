<?php

namespace Tests\Feature\SCM;

use App\Models\ClassRecord\SchoolYearQuarter;
use App\Models\SCM\ScmAttendanceOverride;
use App\Models\SCM\ScmManualCase;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\SCM\ScmOverrideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ScmOverrideServiceTest extends TestCase
{
    use BuildsScmWorld, RefreshDatabase;

    private ScmOverrideService $svc;

    private int $sid;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildScmWorld(7);
        $this->svc = app(ScmOverrideService::class);
        $this->sid = $this->makeScmStudent('ALPHA', 'Al', 'M');
        $this->enrollScm($this->sid);
        $this->user = User::factory()->create();
    }

    private function row(array $o = []): array
    {
        return array_merge(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'month' => '2026-07', 'category' => 'UT', 'value' => 0, 'reason' => 'No slips in Q1'], $o);
    }

    private function system(int $ut = 3): array
    {
        return [$this->sid => ['2026-07' => ['ET' => 0, 'UT' => $ut, 'ECC' => 0, 'UCC' => 0, 'EA' => 0, 'UA' => 0, 'inc_uniform' => 1, 'points' => round($ut * 0.2, 2)]]];
    }

    public function test_override_of_zero_replaces_a_nonzero_system_count_and_recomputes_points(): void
    {
        ScmAttendanceOverride::create($this->row(['value' => 0]));

        [$map, $adj] = $this->svc->applyAttendance($this->system(3), $this->section->id, $this->sy->id, [$this->sid], ['2026-07']);

        $this->assertSame(0, $map[$this->sid]['2026-07']['UT']);
        $this->assertSame(0.0, $map[$this->sid]['2026-07']['points']);
        $this->assertSame(1, $map[$this->sid]['2026-07']['inc_uniform']);          // untouched field survives
        $this->assertSame([$this->sid, '2026-07', 'UT', 3, 0], [$adj[0]['student_id'], $adj[0]['month'], $adj[0]['category'], $adj[0]['system'], $adj[0]['value']]);
        $this->assertSame('No slips in Q1', $adj[0]['reason']);
    }

    public function test_override_creates_a_month_that_had_no_system_data(): void
    {
        ScmAttendanceOverride::create($this->row(['month' => '2026-08', 'category' => 'UA', 'value' => 2]));

        [$map] = $this->svc->applyAttendance([], $this->section->id, $this->sy->id, [$this->sid], ['2026-07', '2026-08']);

        $this->assertSame(2, $map[$this->sid]['2026-08']['UA']);
        $this->assertSame(2.0, $map[$this->sid]['2026-08']['points']);
    }

    public function test_overrides_for_students_off_the_roster_or_months_out_of_scope_are_ignored(): void
    {
        ScmAttendanceOverride::create($this->row(['student_id' => 999999, 'value' => 5]));
        ScmAttendanceOverride::create($this->row(['month' => '2026-11', 'value' => 5]));

        [$map, $adj] = $this->svc->applyAttendance($this->system(3), $this->section->id, $this->sy->id, [$this->sid], ['2026-07']);

        $this->assertSame([], $adj);
        $this->assertSame(3, $map[$this->sid]['2026-07']['UT']);
        $this->assertArrayNotHasKey(999999, $map);
    }

    public function test_manual_cases_merge_only_inside_the_window_and_count_in_context(): void
    {
        $in = ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'Cutting classes', 'status' => 'resolved', 'action_taken' => 'Counselling', 'reason' => 'Module not live in Q1']);
        ScmManualCase::create(['section_id' => $this->section->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-10-15', 'offense' => 'Later case', 'status' => 'filed', 'reason' => 'x']);

        [$cases, $context, $adj] = $this->svc->mergeCases([], [$this->sid => ['discipline' => 1, 'clinic' => 0]], $this->section->id, $this->sy->id, [$this->sid], '2026-07-01', '2026-09-30');

        $this->assertCount(1, $cases[$this->sid]);
        $this->assertSame(['MANUAL-'.$in->id, 'Cutting classes', '2026-08-05', 'resolved', 'Counselling', true],
            [$cases[$this->sid][0]['case_no'], $cases[$this->sid][0]['offense'], $cases[$this->sid][0]['date'], $cases[$this->sid][0]['status'], $cases[$this->sid][0]['sanction'], $cases[$this->sid][0]['manual']]);
        $this->assertSame(2, $context[$this->sid]['discipline']);                  // 1 system + 1 manual
        $this->assertSame('Module not live in Q1', $adj[0]['reason']);
    }

    public function test_save_attendance_upserts_resets_and_audits(): void
    {
        $packet = $this->makeScmPacket();
        $cell = ['student_id' => $this->sid, 'month' => '2026-07', 'category' => 'UT'];

        $this->svc->saveAttendance($packet, [$cell + ['value' => 4]], 'Slips never issued', $this->user->id);
        $this->svc->saveAttendance($packet, [$cell + ['value' => 1]], 'Corrected', $this->user->id);
        $this->assertSame(1, ScmAttendanceOverride::count());
        $this->assertSame([1, 'Corrected'], [ScmAttendanceOverride::first()->value, ScmAttendanceOverride::first()->reason]);

        $this->svc->saveAttendance($packet, [$cell + ['value' => null]], null, $this->user->id);   // reset
        $this->assertSame(0, ScmAttendanceOverride::count());
        $this->svc->saveAttendance($packet, [$cell + ['value' => null]], null, $this->user->id);   // reset again: no-op, no error

        $this->assertTrue(AuditLog::where('action', 'scm.adjustments.attendance')->where('auditable_id', $packet->id)->exists());
    }

    public function test_save_attendance_rejects_missing_reason_off_roster_student_and_out_of_window_month(): void
    {
        $packet = $this->makeScmPacket();
        $cell = ['student_id' => $this->sid, 'month' => '2026-07', 'category' => 'UT', 'value' => 1];

        foreach ([
            [[$cell], ''],
            [[$cell], null],
            [[['student_id' => 999999] + $cell], 'r'],
            [[['month' => '2027-05'] + $cell], 'r'],
            [[['month' => '2026-05'] + $cell], 'r'],
        ] as [$changes, $reason]) {
            try {
                $this->svc->saveAttendance($packet, $changes, $reason, $this->user->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame(0, ScmAttendanceOverride::count());
            }
        }
    }

    public function test_allowed_months_span_year_start_through_the_packet_quarter_end(): void
    {
        SchoolYearQuarter::create(['school_year_id' => $this->sy->id, 'quarter' => 2, 'start_date' => '2026-10-01', 'end_date' => '2026-12-15']);

        $this->assertSame(['2026-07', '2026-08', '2026-09'], $this->svc->allowedMonths($this->makeScmPacket(1)));
        $this->assertSame(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], $this->svc->allowedMonths($this->makeScmPacket(2)));
    }

    public function test_save_case_validates_roster_and_quarter_window_then_updates_and_deletes(): void
    {
        $packet = $this->makeScmPacket();
        $data = ['student_id' => $this->sid, 'incident_date' => '2026-08-05', 'offense' => 'Tardiness', 'status' => 'filed', 'action_taken' => null, 'reason' => 'Backfill'];

        $case = $this->svc->saveCase($packet, $data, $this->user->id);
        $this->assertSame(['2026-08-05', $this->user->id], [$case->incident_date->toDateString(), $case->created_by]);

        $updated = $this->svc->saveCase($packet, ['status' => 'resolved'] + $data, $this->user->id, $case);
        $this->assertSame([$case->id, 'resolved'], [$updated->id, $updated->status]);

        foreach ([['incident_date' => '2026-10-05'], ['student_id' => 999999]] as $bad) {
            try {
                $this->svc->saveCase($packet, $bad + $data, $this->user->id);
                $this->fail('expected ValidationException');
            } catch (ValidationException) {
            }
        }

        $this->svc->deleteCase($packet, $case, $this->user->id);
        $this->assertSame(0, ScmManualCase::count());
    }

    public function test_save_case_refuses_a_case_of_another_section(): void
    {
        $other = $this->makeScmSection(7);
        $foreign = ScmManualCase::create(['section_id' => $other->id, 'school_year_id' => $this->sy->id, 'student_id' => $this->sid,
            'incident_date' => '2026-08-05', 'offense' => 'x', 'status' => 'filed', 'reason' => 'x']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->svc->deleteCase($this->makeScmPacket(), $foreign, $this->user->id);
    }

    public function test_panel_exposes_roster_quarter_months_system_values_overrides_and_cases(): void
    {
        $packet = $this->makeScmPacket();
        ScmAttendanceOverride::create($this->row(['value' => 2]));

        $panel = $this->svc->panel($packet);

        $this->assertSame([$this->sid], array_column($panel['students'], 'id'));
        $this->assertSame(['2026-07', '2026-08', '2026-09'], array_column($panel['months'], 'key'));
        $this->assertSame(2, $panel['overrides'][$this->sid.'|2026-07|UT']['value']);
        $this->assertSame([], $panel['cases']);
        $this->assertSame(['2026-07-01', '2026-09-30'], [$panel['quarter']['start'], $panel['quarter']['end']]);
        $this->assertSame([], $panel['unexcused_dates']);
    }
}
