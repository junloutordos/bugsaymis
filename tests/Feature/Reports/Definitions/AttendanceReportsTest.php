<?php

namespace Tests\Feature\Reports\Definitions;

use App\Models\Division;
use App\Models\HR\DtrRecord;
use App\Models\HR\OnlineTimePunch;
use App\Models\User;
use App\Models\WFHAttendance;
use App\Services\Reports\Definitions\Attendance\AbsencesReport;
use App\Services\Reports\Definitions\Attendance\DtrSummaryReport;
use App\Services\Reports\Definitions\Attendance\OvertimeReport;
use App\Services\Reports\Definitions\Attendance\TardinessRankingReport;
use App\Services\Reports\Definitions\Attendance\WfhComplianceReport;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportResult;
use App\Services\Reports\ReportRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\TestCase;

class AttendanceReportsTest extends TestCase
{
    use CreatesReportViewers, RefreshDatabase;

    private const RANGE = ['date_from' => '2026-03-01', 'date_to' => '2026-03-31'];

    private function runReport(ReportDefinition $definition, array $input = [], ?User $viewer = null): ReportResult
    {
        $viewer ??= $this->viewerWith(['reports.attendance', 'reports.all-divisions']);
        $runner = app(ReportRunner::class);

        return $runner->run($definition, $runner->filtersFor($definition, array_merge(self::RANGE, $input)), $viewer);
    }

    private function dtr(User $u, string $date, string $status, array $extra = []): void
    {
        DtrRecord::create(array_merge(['user_id' => $u->id, 'work_date' => $date, 'attendance_status' => $status], $extra));
    }

    public function test_dtr_summary_aggregates_per_employee_within_range(): void
    {
        $ana = $this->employee(['name' => 'Ana']);
        $this->dtr($ana, '2026-03-02', 'present', ['late_minutes' => 10, 'undertime_minutes' => 5]);
        $this->dtr($ana, '2026-03-03', 'wfh', ['overtime_minutes' => 60]);
        $this->dtr($ana, '2026-03-04', 'half_day');
        $this->dtr($ana, '2026-03-05', 'absent');
        $this->dtr($ana, '2026-03-06', 'on_leave');
        $this->dtr($ana, '2026-04-01', 'absent'); // outside range
        $student = $this->employee(['name' => 'Ghost', 'account_type' => 'student']);
        $this->dtr($student, '2026-03-02', 'present');

        $result = $this->runReport(app(DtrSummaryReport::class));
        $row = $result->rows->first();

        $this->assertCount(1, $result->rows);
        $this->assertSame('Ana', $row['name']);
        $this->assertEquals(2.5, $row['days_present']);
        $this->assertEquals(1, $row['days_absent']);
        $this->assertEquals(1, $row['days_on_leave']);
        $this->assertEquals(10, $row['late_minutes']);
        $this->assertEquals(5, $row['undertime_minutes']);
        $this->assertEquals(60, $row['overtime_minutes']);
    }

    public function test_dtr_summary_respects_division_scope(): void
    {
        $cid = Division::create(['division_name' => 'CID', 'acronym' => 'CID', 'status' => 'active']);
        $fad = Division::create(['division_name' => 'FAD', 'acronym' => 'FAD', 'status' => 'active']);
        $chief = $this->viewerWith(['reports.attendance'], ['division_id' => $cid->id]);
        $mine = $this->employee(['name' => 'Mine', 'division_id' => $cid->id]);
        $theirs = $this->employee(['name' => 'Theirs', 'division_id' => $fad->id]);
        $this->dtr($mine, '2026-03-02', 'present');
        $this->dtr($theirs, '2026-03-02', 'present');

        $this->assertSame(['Mine'], $this->runReport(app(DtrSummaryReport::class), [], $chief)->rows->pluck('name')->all());
        $this->assertCount(0, $this->runReport(app(DtrSummaryReport::class), ['division_id' => $fad->id], $chief)->rows);
    }

    public function test_tardiness_ranking_orders_by_total_minutes_and_limits(): void
    {
        $a = $this->employee(['name' => 'Low']);
        $b = $this->employee(['name' => 'High']);
        $c = $this->employee(['name' => 'None']);
        $this->dtr($a, '2026-03-02', 'present', ['late_minutes' => 5]);
        $this->dtr($b, '2026-03-02', 'present', ['late_minutes' => 30, 'undertime_minutes' => 15]);
        $this->dtr($b, '2026-03-03', 'present', ['late_minutes' => 10]);
        $this->dtr($c, '2026-03-02', 'present');

        $result = $this->runReport(app(TardinessRankingReport::class), ['top' => 10]);

        $this->assertSame(['High', 'Low'], $result->rows->pluck('name')->all());
        $this->assertEquals(55, $result->rows->first()['total_minutes']);
        $this->assertEquals(2, $result->rows->first()['late_days']);
        $this->assertSame([1, 2], $result->rows->pluck('rank')->all());
    }

    public function test_absences_lists_dates(): void
    {
        $a = $this->employee(['name' => 'Ana']);
        $this->dtr($a, '2026-03-04', 'absent');
        $this->dtr($a, '2026-03-09', 'absent');
        $this->dtr($a, '2026-03-10', 'present');

        $row = $this->runReport(app(AbsencesReport::class))->rows->first();

        $this->assertEquals(2, $row['absent_days']);
        $this->assertSame('Mar 4, Mar 9', $row['dates']);
    }

    public function test_overtime_converts_minutes_to_hours(): void
    {
        $a = $this->employee(['name' => 'Ana']);
        $this->dtr($a, '2026-03-04', 'present', ['overtime_minutes' => 90]);
        $this->dtr($a, '2026-03-05', 'present', ['overtime_minutes' => 30]);

        $row = $this->runReport(app(OvertimeReport::class))->rows->first();

        $this->assertEquals(120, $row['overtime_minutes']);
        $this->assertEquals(2.0, $row['overtime_hours']);
    }

    public function test_wfh_compliance_counts_complete_incomplete_and_verified_punch_days(): void
    {
        $a = $this->employee(['name' => 'Ana']);
        WFHAttendance::create(['user_id' => $a->id, 'date' => '2026-03-02', 'time_in' => '2026-03-02 08:00:00', 'time_out' => '2026-03-02 17:00:00']);
        WFHAttendance::create(['user_id' => $a->id, 'date' => '2026-03-03', 'time_in' => '2026-03-03 08:00:00']);
        $punch = fn (string $date, string $status) => OnlineTimePunch::forceCreate([
            'user_id' => $a->id, 'work_date' => $date, 'punch_type' => 'time_in_am',
            'punched_at' => $date.' 08:00:00', 'match_status' => $status,
        ]);
        $punch('2026-03-04', 'verified');
        $punch('2026-03-05', 'rejected'); // a failed match is not compliance

        $row = $this->runReport(app(WfhComplianceReport::class))->rows->first();

        $this->assertEquals(2, $row['wfh_logs']);
        $this->assertEquals(1, $row['wfh_complete']);
        $this->assertEquals(1, $row['wfh_incomplete']);
        $this->assertEquals(1, $row['online_punch_days']);
    }
}
